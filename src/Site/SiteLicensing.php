<?php

declare(strict_types=1);

namespace Larena\Licensing\Site;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

/**
 * The site's one answer to «may this run?» (owner decisions 2026-11-25): code asks for a right to a function,
 * `allows('telephony.ai_voice')`, never for a plan. Paid or free is catalog data: the signed snapshot lists what the
 * site has; the shipped catalog makes its `free` capabilities free for everyone, and the configuration may add more.
 *
 * - a test address ({@see DevelopmentAccess}) → allowed, state `development`;
 * - a capability the catalog makes free → allowed;
 * - a verified snapshot listing the capability → allowed: while fresh (`active`), past its lifetime or with the
 *   clock set back (`stale`), and after the licence ended (`expired`: installed code keeps working);
 * - anything else → denied with the reason: no snapshot, a snapshot that does not verify, a revoked licence, a
 *   capability not listed.
 *
 * Time only moves forward here: «now» is the latest of the clock, the latest time the site has seen and the
 * snapshot's own issue date, so setting the clock back gains nothing and is reported. The public site never asks
 * this for its looks: warnings belong to the admin only.
 */
final class SiteLicensing
{
    /** A long-running worker reads the kept snapshot again after this long. */
    private const int REREAD_SECONDS = 300;

    private ?SiteLicenseStatus $status = null;

    private int $evaluatedAt = 0;

    /**
     * @param list<string>                     $freeCapabilities catalog data: capabilities free for every site
     * @param (Closure(): DateTimeImmutable)|null $clock
     */
    public function __construct(
        private readonly SnapshotVerifier $verifier,
        private readonly SnapshotStore $store,
        private readonly DevelopmentAccess $development,
        private readonly string $siteHost,
        private readonly array $freeCapabilities = [],
        private readonly ?Closure $clock = null,
        private readonly ?LicenceRefusals $refusals = null,
    ) {
    }

    public function allows(string $capability): bool
    {
        return $this->decide($capability)->allowed;
    }

    /** Whether the catalog (or the site's configuration) makes the capability free for every site. */
    public function isFree(string $capability): bool
    {
        return in_array($capability, $this->freeCapabilities, true);
    }

    public function decide(string $capability): SiteLicenseDecision
    {
        $status = $this->status();
        if ($status->state === LicensingState::Development) {
            return new SiteLicenseDecision($capability, true, $status->reasonCode, $status->state);
        }
        if (in_array($capability, $this->freeCapabilities, true)) {
            return new SiteLicenseDecision($capability, true, 'capability_free', $status->state);
        }
        if (!$status->capabilitiesCount() || $status->snapshot === null) {
            return new SiteLicenseDecision($capability, false, $status->reasonCode, $status->state);
        }
        if (!in_array($capability, $status->snapshot->capabilities, true)) {
            return new SiteLicenseDecision($capability, false, 'capability_not_entitled', $status->state);
        }
        // A capability held only by a running trial closes at that trial's end, as a revoked licence does: the admin
        // stops offering it, the public site is never touched. The clock cannot be set back past the snapshot's issue.
        $trialEnd = $status->snapshot->trialEnd($capability);
        if ($trialEnd !== null) {
            $now = max($this->clock(), $status->snapshot->issuedAt);
            if ($now > $trialEnd) {
                return new SiteLicenseDecision($capability, false, 'trial_ended', $status->state);
            }
        }

        return new SiteLicenseDecision($capability, true, $status->reasonCode, $status->state);
    }

    /**
     * Whether a release of a package published at `$releasedAt` may be installed: updates come only for releases
     * up to the snapshot's «updates until» date of that package (or `*`). A snapshot that names no date gives no
     * paid update.
     */
    public function allowsUpdate(string $package, DateTimeImmutable $releasedAt): SiteLicenseDecision
    {
        $status = $this->status();
        if ($status->state === LicensingState::Development) {
            return new SiteLicenseDecision($package, true, $status->reasonCode, $status->state);
        }
        if (!$status->capabilitiesCount() || $status->snapshot === null) {
            return new SiteLicenseDecision($package, false, $status->reasonCode, $status->state);
        }
        $until = $status->snapshot->updatesUntil($package);
        if ($until === null) {
            return new SiteLicenseDecision($package, false, 'updates_until_missing', $status->state);
        }
        if ($releasedAt > $until) {
            return new SiteLicenseDecision($package, false, 'updates_period_ended', $status->state);
        }

        return new SiteLicenseDecision($package, true, 'updates_within_period', $status->state);
    }

    /**
     * How many the plan allows of one limit (`storage.records`), from the snapshot's `limits` while its capabilities
     * count. Null: not limited (no such limit, a test address, or no snapshot that counts: then the capability itself
     * is what is closed).
     */
    public function limit(string $id): ?int
    {
        $status = $this->status();
        if ($status->state === LicensingState::Development || !$status->capabilitiesCount()) {
            return null;
        }

        return $status->snapshot?->limit($id);
    }

    /**
     * When the main licence moved to an offer with lower limits (the snapshot's `downgraded_at`), while its
     * capabilities count; null when the snapshot does not say.
     */
    public function downgradedAt(): ?DateTimeImmutable
    {
        $status = $this->status();
        if ($status->state === LicensingState::Development || !$status->capabilitiesCount()) {
            return null;
        }

        return $status->snapshot?->downgradedAt;
    }

    /** The site's «now»: the clock, never earlier than the latest time seen or the kept snapshot's issue. */
    public function now(): DateTimeImmutable
    {
        $now = $this->clock();
        $issued = $this->status()->snapshot?->issuedAt;

        return $issued !== null && $issued > $now ? $issued : $now;
    }

    /**
     * Whether an «updates until» date is behind (matrix 10b, variant C): the day after it has begun in the site's «now»
     * (UTC days). The installed code keeps working; only newer releases stop.
     */
    public function updatesEnded(DateTimeImmutable $until): bool
    {
        $utc = new DateTimeZone('UTC');

        return $until->setTimezone($utc)->format('Y-m-d') < $this->now()->setTimezone($utc)->format('Y-m-d');
    }

    public function updatesUntil(string $package): ?DateTimeImmutable
    {
        $status = $this->status();

        return $status->capabilitiesCount() ? $status->snapshot?->updatesUntil($package) : null;
    }

    /**
     * When a trial ends, while the kept snapshot counts. With a capability that the snapshot names in `trials`, the exact
     * end Larena Server gives for that capability's trial. Otherwise, while the licence status is `trial`, the snapshot's
     * `fresh_until` (the server keeps it within the trial end), an older snapshot's only hint. Null without a trial.
     */
    public function trialUntil(?string $capability = null): ?DateTimeImmutable
    {
        $status = $this->status();
        if (!$status->capabilitiesCount() || $status->snapshot === null) {
            return null;
        }
        $exact = $capability === null ? null : $status->snapshot->trialEnd($capability);
        if ($exact !== null) {
            return $exact;
        }
        if ($status->snapshot->licenceStatus !== 'trial') {
            return null;
        }

        return $status->snapshot->declaredFreshUntil ?? $status->snapshot->freshUntil();
    }

    public function status(): SiteLicenseStatus
    {
        if ($this->status === null || time() - $this->evaluatedAt > self::REREAD_SECONDS) {
            $this->status = $this->evaluate();
            $this->evaluatedAt = time();
        }

        return $this->status;
    }

    /**
     * Takes a snapshot from the server (`refresh`) or a file (`file`) after checking it: signature, key, format,
     * product, not issued in the future, this site's address when it names addresses (a file must name it), and
     * not older than the snapshot already kept for the same site id (after the site key moved to another site the new
     * site's snapshot is taken even when the old one was issued later). Returns it; the kept one stays when it is
     * refused.
     */
    public function accept(string $envelopeJson, string $origin): VerifiedSnapshot
    {
        $now = $this->clock();
        $envelope = SnapshotVerifier::envelope($envelopeJson);
        $snapshot = $this->verifier->verify($envelope, $now);
        $this->checkSite($snapshot, $origin);
        // Anti-rollback holds for the same site: a snapshot of another site id (the site key was changed to another
        // site's) is not compared with the one it replaces; its own address check above still binds it.
        $kept = $this->keptVerified();
        if ($kept !== null && $kept->site === $snapshot->site && $snapshot->issuedAt < $kept->issuedAt) {
            throw new SnapshotRefused('licensing_snapshot_older_than_kept');
        }
        $this->store->keep($envelope, $origin, $now);
        $this->status = null;
        $this->refusals?->forget();

        return $snapshot;
    }

    /**
     * The ordinary refresh, one for the admin, the daily command and the check before a coupon is spent: the source's
     * answer accepted and kept, else a {@see SnapshotRefused} (this site refused it) or the source's own failure. A
     * failure is kept for «Лицензия» and logged under `$operation`; the last good snapshot stays.
     */
    public function refresh(SnapshotSource $source, string $operation = 'licence_refresh'): VerifiedSnapshot
    {
        try {
            $answer = $source->fetch();
        } catch (RuntimeException $failure) {
            try {
                $this->markSeen();
            } catch (RuntimeException) {
                // The kept snapshot stays as it is; the failure of the request is what matters here.
            }
            $code = LicenceRefusals::code($failure);
            // Without a site key nothing was asked: the page already says that there is no key.
            $this->refused($operation, $code, $code !== 'licensing_site_key_missing');
            throw $failure;
        }
        try {
            return $this->accept($answer, SnapshotStore::REFRESH);
        } catch (RuntimeException $failure) {
            $refused = $failure instanceof SnapshotRefused ? $failure : new SnapshotRefused('licensing_store_unwritable');
            $this->refused($operation, $refused->reason());
            throw $refused;
        }
    }

    /** Notes why an answer was not taken: a line in the application's log and, with `$keep`, the reason «Лицензия» shows. */
    public function refused(string $operation, string $code, bool $keep = true): void
    {
        if ($keep) {
            $this->refusals?->keep($code, $this->clock());
        }
        $this->refusals?->log($operation, $code);
    }

    /** @return array{code: string, by: string, at: string}|null why the site last did not get its licence; null once it did */
    public function lastRefusal(): ?array
    {
        return $this->refusals?->last();
    }

    /**
     * The kept snapshot for showing only, checked as {@see status()} checks it, on a test address too; null when there
     * is none. No decision reads it: a development copy stays open whatever its licence says.
     *
     * @throws SnapshotRefused when it cannot be read or does not verify
     */
    public function shownSnapshot(): ?VerifiedSnapshot
    {
        $kept = $this->store->load();
        if ($kept === null) {
            return null;
        }
        $snapshot = $this->verifier->verify($kept->envelope);
        $this->checkSite($snapshot, $kept->origin);

        return $snapshot;
    }

    /** Reads the state again on the next question (after the developer key or its access changed). */
    public function reread(): void
    {
        $this->status = null;
    }

    /** Notes the current time as seen, so a clock set back later is caught. */
    public function markSeen(): void
    {
        $this->store->seen($this->clock());
    }

    private function evaluate(): SiteLicenseStatus
    {
        $development = $this->development->reason($this->siteHost);
        if ($development !== null) {
            return new SiteLicenseStatus(LicensingState::Development, $development);
        }
        try {
            $kept = $this->store->load();
            if ($kept === null) {
                return new SiteLicenseStatus(LicensingState::Missing, 'snapshot_missing');
            }
            $snapshot = $this->verifier->verify($kept->envelope);
            $this->checkSite($snapshot, $kept->origin);
        } catch (SnapshotRefused $refused) {
            return new SiteLicenseStatus(LicensingState::Invalid, $refused->reason());
        }

        $clock = $this->clock();
        $latest = max($kept->seenAt, $snapshot->issuedAt);
        $clockSetBack = $clock->getTimestamp() + SnapshotVerifier::CLOCK_SKEW_SECONDS < $latest->getTimestamp();
        $now = $clock > $latest ? $clock : $latest;

        return match ($snapshot->licenceStatus) {
            'missing' => new SiteLicenseStatus(LicensingState::Missing, 'licence_missing', $snapshot, $clockSetBack),
            // §5.2: suspended and revoked differ from expired (paid functions closed, not «installed code works»).
            'revoked' => new SiteLicenseStatus(LicensingState::Revoked, 'licence_revoked', $snapshot, $clockSetBack),
            'suspended' => new SiteLicenseStatus(LicensingState::Suspended, 'licence_suspended', $snapshot, $clockSetBack),
            'expired' => new SiteLicenseStatus(LicensingState::Expired, 'licence_expired', $snapshot, $clockSetBack),
            default => match (true) {
                $now > $snapshot->freshUntil() => new SiteLicenseStatus(LicensingState::Stale, 'snapshot_not_refreshed', $snapshot, $clockSetBack),
                $clockSetBack => new SiteLicenseStatus(LicensingState::Stale, 'clock_set_back', $snapshot, true),
                default => new SiteLicenseStatus(LicensingState::Active, 'licence_' . $snapshot->licenceStatus, $snapshot),
            },
        };
    }

    /** A snapshot that names addresses must name this one; a snapshot loaded from a file must name addresses. */
    private function checkSite(VerifiedSnapshot $snapshot, string $origin): void
    {
        if ($snapshot->siteHosts === null) {
            if ($origin === SnapshotStore::FILE) {
                throw new SnapshotRefused('licensing_snapshot_not_bound');
            }

            return;
        }
        if (!SnapshotVerifier::names($snapshot, $this->siteHost)) {
            throw new SnapshotRefused('licensing_snapshot_other_site');
        }
    }

    private function keptVerified(): ?VerifiedSnapshot
    {
        try {
            $kept = $this->store->load();

            return $kept === null ? null : $this->verifier->verify($kept->envelope);
        } catch (SnapshotRefused) {
            return null;
        }
    }

    private function clock(): DateTimeImmutable
    {
        return ($this->clock !== null ? ($this->clock)() : new DateTimeImmutable())->setTimezone(new DateTimeZone('UTC'));
    }
}
