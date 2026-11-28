<?php

declare(strict_types=1);

namespace Larena\Licensing\Site;

/**
 * What the admin's alert bar says about the licence, without the admin package: an id, a level (`danger`, `warning`, `info`),
 * the words' key in `larena-licensing::licensing.alerts.*` and their values. Nothing when the licence is fine, and
 * nothing for a site that never asked for a licence (no site key, no snapshot). The public site never shows any of it.
 */
final readonly class LicensingAdminSignal
{
    /** «Дополнения» in the admin: where a removed addon is installed again, tried or bought. */
    public const string ADDONS_ROUTE = 'larena.admin.addons.index';

    /** «Лицензия» in the admin: where the licence is checked again («Обновить сейчас») after a suspension is lifted. */
    public const string LICENCE_ROUTE = 'larena.admin.licence.index';

    /**
     * @param array<string,string> $replace
     * @param ?string              $route   a route of the admin the alert's button goes to (its words: `actions.<textKey>`)
     * @param ?int                 $days    a number of days the words say (`:days` with its plural word `:days_word`)
     */
    public function __construct(
        public string $id,
        public string $level,
        public string $textKey,
        public array $replace = [],
        public ?string $route = null,
        public ?int $days = null,
    ) {
    }

    /**
     * What the admin says about the data (matrices 20 and 26): every removed addon whose data is kept read-only, and
     * every plan limit the site is above — during the grace period «через N дней сверх лимита — только чтение», after
     * it «сверх лимита — только чтение». The words of a limit are `limits.<id>`; `:limit` is replaced by the caller.
     *
     * @return list<self>
     */
    public static function forData(SiteDataAccess $data): array
    {
        $signals = [];
        foreach ($data->removedAddons() as $addon) {
            $signals[] = new self('licensing:addon-removed:' . str_replace('/', '.', $addon['package']), 'warning', 'addon_removed',
                ['package' => $addon['package'], 'date' => self::day($addon['removed_at'])], self::ADDONS_ROUTE);
        }
        foreach ($data->overLimits() as $over) {
            $replace = ['limit' => $over['limit'], 'used' => (string) $over['used'], 'allowed' => (string) $over['allowed'],
                'date' => $over['grace_until']->format('d.m.Y')];
            $signals[] = $over['read_only']
                ? new self('licensing:downgrade:' . $over['limit'], 'warning', 'downgrade_read_only', $replace, self::ADDONS_ROUTE)
                : new self('licensing:downgrade:' . $over['limit'], 'warning', 'downgrade_grace', $replace, self::ADDONS_ROUTE, $over['days_left']);
        }

        return $signals;
    }

    /**
     * Matrix 10b (variant C): «Обновления для <name> закончились <date> — продлите, чтобы получать исправления», one
     * `info` per product or addon whose «updates until» is behind; it keeps working. The id stays the same for the
     * product (`licensing:updates-ended:product`) and per addon by its first capability (the same whether the list came
     * from the server or the catalog), so a person who hides it hides that one. `:name` is the addon's title; when
     * `name_key` is given (a catalog title, the product) the caller says it in words. Nothing on a test address, and
     * nothing for the product when the licence has ended (its own alert says so).
     *
     * @param list<array<string, mixed>> $addons SiteAddons::list()['addons']
     * @return list<self>
     */
    public static function forUpdates(SiteLicensing $licensing, array $addons): array
    {
        $status = $licensing->status();
        if ($status->snapshot === null || $status->state === LicensingState::Development) {
            return [];
        }
        $signals = [];
        $product = $status->snapshot->updatesUntil['*'] ?? null;
        $ended = [LicensingState::Expired, LicensingState::Suspended, LicensingState::Revoked];
        if ($product !== null && !in_array($status->state, $ended, true) && $licensing->updatesEnded($product)) {
            $signals[] = new self('licensing:updates-ended:product', 'info', 'updates_ended',
                ['name' => 'Larena', 'name_key' => 'larena-licensing::licensing.alerts.product', 'date' => $product->format('d.m.Y')], self::ADDONS_ROUTE);
        }
        $seen = [];
        foreach ($addons as $addon) {
            if (($addon['updates_ended'] ?? false) !== true || !is_string($addon['until'] ?? null) || !is_array($addon['capabilities'] ?? null)) {
                continue;
            }
            $capabilities = array_values(array_filter($addon['capabilities'], 'is_string'));
            sort($capabilities);
            $id = 'licensing:updates-ended:' . ($capabilities[0] ?? (string) ($addon['offer'] ?? ''));
            if (isset($seen[$id]) || preg_match('/\A[a-z0-9][a-z0-9._:-]{0,190}\z/D', $id) !== 1) {
                continue;
            }
            $seen[$id] = true;
            $title = is_string($addon['title'] ?? null) && $addon['title'] !== '' ? $addon['title'] : (string) ($addon['offer'] ?? '');
            $signals[] = new self($id, 'info', 'updates_ended_addon', ['name' => $title, 'date' => self::day($addon['until'])]
                + (is_string($addon['title_key'] ?? null) && ($addon['title'] ?? null) === null ? ['name_key' => $addon['title_key']] : []), self::ADDONS_ROUTE);
        }

        return $signals;
    }

    private static function day(string $atom): string
    {
        $date = \DateTimeImmutable::createFromFormat(DATE_ATOM, $atom);

        return $date === false ? '' : $date->format('d.m.Y');
    }

    public static function for(SiteLicenseStatus $status, bool $hasSiteKey): ?self
    {
        $date = $status->issuedAt()?->format('d.m.Y') ?? '';

        return match ($status->state) {
            LicensingState::Active => null,
            LicensingState::Development => new self('licensing:development', 'info', 'development'),
            LicensingState::Stale => $status->reasonCode === 'clock_set_back'
                ? new self('licensing:clock', 'warning', 'clock_set_back', ['date' => $date])
                : new self('licensing:stale', 'warning', 'stale', ['date' => $date]),
            LicensingState::Expired => new self('licensing:expired', 'warning', 'expired'),
            // §5.2/§5.3: paid functions are closed — danger, never hidden; «Лицензия» to check it again.
            LicensingState::Suspended => new self('licensing:suspended', 'danger', 'suspended', [], self::LICENCE_ROUTE),
            LicensingState::Revoked => new self('licensing:revoked', 'danger', 'revoked', [], self::LICENCE_ROUTE),
            LicensingState::Missing => $status->reasonCode === 'snapshot_missing' && $hasSiteKey
                ? new self('licensing:missing', 'warning', 'missing')
                : null,
            LicensingState::Invalid => new self('licensing:invalid', 'warning', 'invalid', ['reason' => $status->reasonCode]),
        };
    }
}
