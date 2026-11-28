<?php

declare(strict_types=1);

namespace Larena\Licensing\Site;

/**
 * What the admin's alert bar says about the licence, without the admin package: an id, a level (`warning`, `info`),
 * the words' key in `larena-licensing::licensing.alerts.*` and their values. Nothing when the licence is fine, and
 * nothing for a site that never asked for a licence (no site key, no snapshot). The public site never shows any of it.
 */
final readonly class LicensingAdminSignal
{
    /** «Дополнения» in the admin: where a removed addon is installed again, tried or bought. */
    public const string ADDONS_ROUTE = 'larena.admin.addons.index';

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
            LicensingState::Expired => $status->reasonCode === 'licence_expired'
                ? new self('licensing:expired', 'warning', 'expired')
                : new self('licensing:revoked', 'warning', 'revoked'),
            LicensingState::Missing => $status->reasonCode === 'snapshot_missing' && $hasSiteKey
                ? new self('licensing:missing', 'warning', 'missing')
                : null,
            LicensingState::Invalid => new self('licensing:invalid', 'warning', 'invalid', ['reason' => $status->reasonCode]),
        };
    }
}
