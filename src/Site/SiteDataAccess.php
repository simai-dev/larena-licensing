<?php

declare(strict_types=1);

namespace Larena\Licensing\Site;

use Closure;
use DateTimeImmutable;
use Larena\Licensing\Catalog\CapabilityCatalog;

/**
 * What may be done with a function's data now (matrices 20 and 26), asked on the server before any write — hidden
 * buttons are only the admin's courtesy. Data is never dropped here: reading and export are always allowed, and
 * every refusal keeps the tables, records and files as they are.
 *
 * A write ({@see write()}) is refused, in this order:
 * 1. `addon_removed` — the function's package was removed ({@see RemovedAddons}) and is not installed again: its data
 *    stays, read-only, until the addon is installed again (same or newer version), which brings editing back;
 * 2. the licensing reason ({@see SiteLicensing::decide()}) — the licence does not hold the function (data stays);
 * 3. above a plan limit (the snapshot's `limits`, counted by the owning package through {@see SiteUsage}):
 *    - more than the plan allows (a downgrade): during the grace period (`downgrade_grace_days`, configuration data,
 *      30 by default, from the snapshot's `downgraded_at`, else from the first sight above the limit) everything works with a warning (`plan_downgrade_grace`); after it, creation and editing are
 *      refused (`plan_limit_exceeded`) and deleting stays allowed, so the site can come back within the limit;
 *    - exactly at the limit: creating one more is refused (`plan_limit_reached`), editing is not.
 *
 * A test address ({@see LicensingState::Development}) has no limits.
 */
final readonly class SiteDataAccess
{
    public const string CREATE = 'create';
    public const string EDIT = 'edit';
    public const string DELETE = 'delete';
    /** A write that may create or change (a form that does both): refused when the data is read-only. */
    public const string WRITE = 'write';

    private const array OPERATIONS = [self::CREATE, self::EDIT, self::DELETE, self::WRITE];

    /** @param Closure(string): bool $installed whether a package is installed in the running release */
    public function __construct(
        private SiteLicensing $licensing,
        private CapabilityCatalog $catalog,
        private RemovedAddons $removed,
        private PlanDowngrades $downgrades,
        private SiteUsage $usage,
        private Closure $installed,
        private int $graceDays = 30,
    ) {
    }

    /** Reading a function's data: always, also after its addon was removed or the plan went down. */
    public function read(string $capability): SiteDataDecision
    {
        return new SiteDataDecision($capability, true, 'data_read_allowed', $this->mode($capability));
    }

    /** Export (the CSV export of storage, a SitePack): always, whatever the licence and the plan. */
    public function export(string $capability): SiteDataDecision
    {
        return new SiteDataDecision($capability, true, 'data_export_allowed', $this->mode($capability));
    }

    /**
     * May a write to the function's data go: `create`, `edit`, `delete` or `write` (create or edit). With a limit id,
     * the site's count for it is `$used`, else the counter registered in {@see SiteUsage}.
     */
    public function write(string $capability, string $operation = self::WRITE, ?string $limit = null, ?int $used = null): SiteDataDecision
    {
        $operation = in_array($operation, self::OPERATIONS, true) ? $operation : self::WRITE;
        if ($this->removedAddon($capability) !== null) {
            return new SiteDataDecision($capability, false, 'addon_removed', SiteDataDecision::READ_ONLY);
        }
        $licence = $this->licensing->decide($capability);
        if (!$licence->allowed) {
            return new SiteDataDecision($capability, false, $licence->reasonCode, SiteDataDecision::READ_ONLY);
        }
        if ($limit === null) {
            return new SiteDataDecision($capability, true, $licence->reasonCode, SiteDataDecision::EDIT);
        }
        $state = $this->limitState($limit, $used);
        if ($state === null) {
            return new SiteDataDecision($capability, true, $licence->reasonCode, SiteDataDecision::EDIT, $limit);
        }
        [$allowed, $count, $graceUntil, $daysLeft] = $state;
        $decision = static fn (bool $ok, string $reason, string $mode): SiteDataDecision
            => new SiteDataDecision($capability, $ok, $reason, $mode, $limit, $allowed, $count, $graceUntil, $daysLeft);
        if ($count > $allowed) {
            if ($daysLeft !== null && $daysLeft > 0) {
                return $decision(true, 'plan_downgrade_grace', SiteDataDecision::GRACE);
            }

            return $operation === self::DELETE
                ? $decision(true, 'plan_over_limit_delete', SiteDataDecision::READ_ONLY)
                : $decision(false, 'plan_limit_exceeded', SiteDataDecision::READ_ONLY);
        }
        if ($operation === self::CREATE && $count + 1 > $allowed) {
            return $decision(false, 'plan_limit_reached', SiteDataDecision::EDIT);
        }

        return $decision(true, $licence->reasonCode, SiteDataDecision::EDIT);
    }

    /** {@see write()}, refusing with {@see SiteDataReadOnly} before the write starts. */
    public function assertWrite(string $capability, string $operation = self::WRITE, ?string $limit = null, ?int $used = null): SiteDataDecision
    {
        $decision = $this->write($capability, $operation, $limit, $used);
        if (!$decision->allowed) {
            throw new SiteDataReadOnly($decision);
        }

        return $decision;
    }

    /**
     * Notes that a package's code was removed and its data kept (the update client, after the removal cycle).
     *
     * @return list<string> the functions that are read-only now
     */
    public function addonRemoved(string $package, ?string $version = null): array
    {
        $capabilities = $this->capabilitiesOf($package);
        $this->removed->mark($package, $capabilities, $version, $this->licensing->now());

        return $capabilities;
    }

    /** A package installed again: editing comes back on the same data. True when it was removed before. */
    public function addonInstalled(string $package): bool
    {
        return $this->removed->clear($package);
    }

    /** @return list<array{package: string, capabilities: list<string>, version: ?string, removed_at: string, data: string}> removed addons not installed again */
    public function removedAddons(): array
    {
        return array_values(array_filter($this->removed->all(), fn (array $addon): bool => !($this->installed)($addon['package'])));
    }

    /**
     * Every counted limit the site is above now, observed (the grace period starts on the first sight).
     *
     * @return list<array{limit: string, allowed: int, used: int, grace_until: DateTimeImmutable, days_left: int, read_only: bool}>
     */
    public function overLimits(): array
    {
        $over = [];
        foreach ($this->usage->limits() as $limit) {
            $state = $this->limitState($limit, null);
            if ($state === null || $state[1] <= $state[0] || $state[2] === null) {
                continue;
            }
            $over[] = ['limit' => $limit, 'allowed' => $state[0], 'used' => $state[1], 'grace_until' => $state[2],
                'days_left' => (int) $state[3], 'read_only' => (int) $state[3] <= 0];
        }

        return $over;
    }

    /** @return array{package: string, capabilities: list<string>, version: ?string, removed_at: string, data: string}|null */
    private function removedAddon(string $capability): ?array
    {
        $package = $this->catalog->get($capability)?->package;
        foreach ($this->removed->all() as $addon) {
            if (($addon['package'] === $package || in_array($capability, $addon['capabilities'], true)) && !($this->installed)($addon['package'])) {
                return $addon;
            }
        }

        return null;
    }

    /**
     * The plan limit, the site's count, the grace end and the days left of it (null while within the limit).
     *
     * @return array{0: int, 1: int, 2: ?DateTimeImmutable, 3: ?int}|null null: not limited, or not counted
     */
    private function limitState(string $limit, ?int $used): ?array
    {
        $allowed = $this->licensing->limit($limit);
        if ($allowed === null) {
            return null;
        }
        $count = $used ?? $this->usage->count($limit);
        if ($count === null) {
            return null;
        }
        $now = $this->licensing->now();
        $since = $this->downgrades->observe($limit, $allowed, $count, $now);
        if ($since === null) {
            return [$allowed, $count, null, null];
        }
        // Larena Server's `downgraded_at` (the moment of the downgrade) stands over the first sight; a later one restarts it.
        $start = $this->licensing->downgradedAt() ?? $since;
        $graceUntil = $start->modify('+' . max(0, $this->graceDays) . ' days');
        $seconds = $graceUntil->getTimestamp() - $now->getTimestamp();

        return [$allowed, $count, $graceUntil, $seconds > 0 ? (int) ceil($seconds / 86400) : 0];
    }

    private function mode(string $capability): string
    {
        return $this->write($capability)->allowed ? SiteDataDecision::EDIT : SiteDataDecision::READ_ONLY;
    }

    /** @return list<string> */
    private function capabilitiesOf(string $package): array
    {
        $ids = [];
        foreach ($this->catalog->all() as $capability) {
            if ($capability->package === $package) {
                $ids[] = $capability->id;
            }
        }

        return $ids;
    }
}
