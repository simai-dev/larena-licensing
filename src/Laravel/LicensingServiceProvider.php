<?php

declare(strict_types=1);

namespace Larena\Licensing\Laravel;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Larena\Licensing\Catalog\CapabilityCatalog;
use Larena\Licensing\Catalog\KnownCapabilities;
use Larena\Licensing\Catalog\SiteCapabilities;
use Larena\Licensing\Contracts\LicensingRuntime;
use Larena\Licensing\Laravel\Console\LicensingDeveloperKeyCommand;
use Larena\Licensing\Laravel\Console\LicensingLoadCommand;
use Larena\Licensing\Laravel\Console\LicensingRefreshCommand;
use Larena\Licensing\Laravel\Console\LicensingStatusCommand;
use Larena\Licensing\Laravel\Console\LicensingTrialCommand;
use Larena\Licensing\Site\AnyDevelopmentAccess;
use Larena\Licensing\Site\DeveloperKeyAccess;
use Larena\Licensing\Site\DeveloperKeyStore;
use Larena\Licensing\Site\DevelopmentAccess;
use Larena\Licensing\Site\FileSnapshotStore;
use Larena\Licensing\Site\LicenceRefusals;
use Larena\Licensing\Site\PlanDowngrades;
use Larena\Licensing\Site\RemovedAddons;
use Larena\Licensing\Site\SiteAddons;
use Larena\Licensing\Site\SiteCoupon;
use Larena\Licensing\Site\SiteDataAccess;
use Larena\Licensing\Site\SiteDeveloperKey;
use Larena\Licensing\Site\SiteKeyStore;
use Larena\Licensing\Site\SiteLicence;
use Larena\Licensing\Site\SiteLicensing;
use Larena\Licensing\Site\SiteLicensingRuntime;
use Larena\Licensing\Site\SiteTrial;
use Larena\Licensing\Site\SiteUsage;
use Larena\Licensing\Site\SnapshotSource;
use Larena\Licensing\Site\SnapshotStore;
use Larena\Licensing\Site\SnapshotVerifier;
use Larena\Licensing\Site\TestAddresses;
use Larena\Licensing\Site\TrustedKeys;
use Psr\Log\LoggerInterface;

/**
 * Licensing in a Larena site (owner decisions 2026-11-25): configuration `larena-licensing`, the site's signed
 * snapshot as the default {@see LicensingRuntime} and as {@see SiteLicensing}, the shipped capability catalog and its
 * read model {@see SiteCapabilities}, the commands
 * `larena:licensing:refresh|load|status|trial|developer-key`, the partner developer key ({@see DeveloperKeyAccess},
 * {@see SiteDeveloperKey}: a development copy by key, Specs §5.6), «Попробовать бесплатно» ({@see SiteTrial}), the admin's licence section
 * ({@see SiteLicence}, {@see SiteCoupon}, {@see SiteAddons}), a daily refresh through the scheduler, and the licence in the admin's
 * alert bar where the admin has one; the data rules of matrices 20 and 26 ({@see SiteDataAccess}: a removed addon's data
 * read-only, a plan downgrade read-only above the limit after the grace period, export always) with the route
 * middleware `larena.licensing.write` and the counters packages register in {@see SiteUsage}. No table, no route,
 * nothing on the public site.
 */
final class LicensingServiceProvider extends ServiceProvider
{
    /** The public entitlement keys the distribution ships: the site's `config/larena-entitlement-keys.php`. */
    public const string ENTITLEMENT_KEYS_CONFIG = 'larena-entitlement-keys';

    /** The request's attribute with the id of a refusal's log line, for the admin's journal to name the same one. */
    public const string REQUEST_ID = 'larena_licensing_request_id';

    /** Set when the update client's site key was copied from the key entered in the admin (not from `.env`). */
    private const string KEY_FROM_ADMIN = 'larena-licensing.site_key_from_admin';

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../../config/larena-licensing.php', 'larena-licensing');

        $this->app->singleton(TrustedKeys::class, static function (Application $app): TrustedKeys {
            $config = $app->make(ConfigRepository::class);

            return TrustedKeys::from(
                [$config->get(self::ENTITLEMENT_KEYS_CONFIG, []), $config->get('larena-licensing.trusted_keys', [])],
                [$config->get('larena-licensing.revoked_key_ids', []), $config->get('update-client.revoked_key_ids', [])],
            );
        });
        $this->app->singleton(SnapshotVerifier::class, static fn (Application $app): SnapshotVerifier => new SnapshotVerifier(
            $app->make(TrustedKeys::class),
            self::product($app->make(ConfigRepository::class)),
        ));
        $this->app->singletonIf(SnapshotStore::class, static function (Application $app): SnapshotStore {
            return new FileSnapshotStore(self::path($app, 'snapshot_path', 'snapshot.json'));
        });
        // Why the site last did not get its licence: next to the kept snapshot, and a line in the application's log.
        $this->app->singletonIf(LicenceRefusals::class, static fn (Application $app): LicenceRefusals => new LicenceRefusals(
            dirname(self::path($app, 'snapshot_path', 'snapshot.json')) . '/last-refusal.json',
            static function (array $line) use ($app): void {
                $app->make(LoggerInterface::class)->warning('larena.licensing.refused', $line + ['request_id' => self::requestId($app)]);
            },
        ));
        // A development copy (§5.5, §5.6): a partner developer key with a verified active access, or a test address.
        $this->app->singletonIf(DeveloperKeyStore::class, static fn (Application $app): DeveloperKeyStore
            => new DeveloperKeyStore(self::path($app, 'developer_key_path', 'developer-key')));
        $this->app->singletonIf(DeveloperKeyAccess::class, static fn (Application $app): DeveloperKeyAccess => new DeveloperKeyAccess(
            $app->make(TrustedKeys::class),
            self::product($app->make(ConfigRepository::class)),
            $app->make(DeveloperKeyStore::class),
            self::path($app, 'developer_access_path', 'developer-access.json'),
        ));
        $this->app->singletonIf(DevelopmentAccess::class, static fn (Application $app): DevelopmentAccess
            => new AnyDevelopmentAccess($app->make(DeveloperKeyAccess::class), new TestAddresses()));
        // The capability catalog the package ships (generated from the Specs registry): its free functions are free.
        $this->app->singletonIf(CapabilityCatalog::class, static fn (): CapabilityCatalog => CapabilityCatalog::shipped());
        $this->app->singleton(SiteLicensing::class, static function (Application $app): SiteLicensing {
            $config = $app->make(ConfigRepository::class);
            $free = $config->get('larena-licensing.free_capabilities', []);

            return new SiteLicensing(
                $app->make(SnapshotVerifier::class),
                $app->make(SnapshotStore::class),
                $app->make(DevelopmentAccess::class),
                self::siteHost($config),
                array_values(array_unique([
                    ...$app->make(CapabilityCatalog::class)->freeIds(),
                    ...array_values(array_filter(is_array($free) ? $free : [], 'is_string')),
                ])),
                refusals: $app->make(LicenceRefusals::class),
            );
        });
        // The functions the site knows now: the shipped catalog plus what the server names (an addon newer than the
        // site's release: its signed snapshot and its addon list), so a new addon needs no new site release.
        $this->app->singletonIf(KnownCapabilities::class, static fn (Application $app): KnownCapabilities => new KnownCapabilities(
            $app->make(CapabilityCatalog::class),
            $app->make(SiteLicensing::class),
            self::addonsPath($app),
        ));
        // Every function the site knows with the site's decision for it, for screens («Возможности сайта»).
        $this->app->singleton(SiteCapabilities::class, static fn (Application $app): SiteCapabilities
            => new SiteCapabilities($app->make(KnownCapabilities::class), $app->make(SiteLicensing::class)));
        // The default answer of every LicensingRuntime caller: the site's signed snapshot. A site may bind its own.
        $this->app->singletonIf(LicensingRuntime::class, static fn (Application $app): LicensingRuntime => new SiteLicensingRuntime($app->make(SiteLicensing::class)));
        // The site key the admin enters, kept outside the web root; the configuration's key stands over it.
        $this->app->singletonIf(SiteKeyStore::class, static function (Application $app): SiteKeyStore {
            $path = $app->make(ConfigRepository::class)->get('larena-licensing.site_key_path');

            return new SiteKeyStore(is_string($path) && $path !== '' ? $path : $app->storagePath('app/larena/licensing/site-key'));
        });
        $this->app->bind(SnapshotSource::class, static fn (Application $app): SnapshotSource => self::source($app, null));

        // «Лицензия и обновления» in the admin: the licence, its actions, coupons and the addon list.
        $this->app->bind(SiteLicence::class, static fn (Application $app): SiteLicence => new SiteLicence(
            $app->make(SiteLicensing::class),
            $app->make(SiteKeyStore::class),
            static fn (?string $key): SnapshotSource => self::source($app, $key),
            self::configuredKey($app->make(ConfigRepository::class)),
        ));
        $this->app->bind(SiteDeveloperKey::class, static fn (Application $app): SiteDeveloperKey => new SiteDeveloperKey(
            $app->make(DeveloperKeyAccess::class),
            $app->make(DeveloperKeyStore::class),
            static fn (): SnapshotSource => self::source($app, null),
            $app->make(SiteLicensing::class),
        ));
        $this->app->bind(SiteCoupon::class, static fn (Application $app): SiteCoupon => new SiteCoupon(
            $app->make(SiteLicensing::class),
            static fn (): SnapshotSource => $app->make(SnapshotSource::class),
        ));
        // Matrices 20 and 26: what may be done with a function's data. Packages register their counters in SiteUsage.
        $this->app->singleton(SiteUsage::class, static fn (): SiteUsage => new SiteUsage());
        $this->app->singletonIf(RemovedAddons::class, static fn (Application $app): RemovedAddons
            => new RemovedAddons(self::path($app, 'removed_addons_path', 'removed-addons.json')));
        $this->app->singletonIf(PlanDowngrades::class, static fn (Application $app): PlanDowngrades
            => new PlanDowngrades(self::path($app, 'downgrades_path', 'downgrades.json')));
        $this->app->bind(SiteDataAccess::class, static function (Application $app): SiteDataAccess {
            $days = $app->make(ConfigRepository::class)->get('larena-licensing.downgrade_grace_days', 30);

            return new SiteDataAccess(
                $app->make(SiteLicensing::class),
                $app->make(CapabilityCatalog::class),
                $app->make(RemovedAddons::class),
                $app->make(PlanDowngrades::class),
                $app->make(SiteUsage::class),
                self::installed(...),
                is_numeric($days) ? max(0, (int) $days) : 30,
            );
        });

        $this->app->bind(SiteAddons::class, static function (Application $app): SiteAddons {
            $shop = $app->make(ConfigRepository::class)->get('larena-licensing.shop_url');

            return new SiteAddons(
                $app->make(SiteLicensing::class),
                $app->make(KnownCapabilities::class),
                static fn (): SnapshotSource => $app->make(SnapshotSource::class),
                self::addonsPath($app),
                self::installed(...),
                is_string($shop) && str_starts_with(strtolower(trim($shop)), 'https://') ? trim($shop) : null,
                $app->make(RemovedAddons::class),
            );
        });

        // «Попробовать бесплатно»: the same sources, settings and site key as the refresh; the admin calls it too.
        $this->app->bind(SiteTrial::class, static fn (Application $app): SiteTrial => new SiteTrial(
            $app->make(SiteLicensing::class),
            $app->make(KnownCapabilities::class),
            static fn (): SnapshotSource => $app->make(SnapshotSource::class),
        ));

        // The licence in the admin's alert bar, where the admin has one (owner decision 2026-11-05).
        if (interface_exists(\Larena\Admin\Contracts\AdminAlertSource::class) && class_exists(\Larena\Admin\Alerts\AdminAlerts::class)) {
            $app = $this->app;
            $this->callAfterResolving(\Larena\Admin\Alerts\AdminAlerts::class, static function (\Larena\Admin\Alerts\AdminAlerts $alerts) use ($app): void {
                $alerts->register('larena/licensing', new LicensingAdminAlertSource(
                    static fn (): SiteLicensing => $app->make(SiteLicensing::class),
                    self::siteKey($app) !== null,
                    static function (\Illuminate\Http\Request $request) use ($app): bool {
                        if (!class_exists(\Larena\Access\Runtime\AccessOperationAuthorizer::class) || !$app->bound(\Larena\Access\Runtime\AccessOperationAuthorizer::class)) {
                            return false;
                        }
                        try {
                            return $app->make(\Larena\Access\Runtime\AccessOperationAuthorizer::class)->authorize($request, 'admin.site_settings.write')->isAllowed();
                        } catch (\Throwable) {
                            return false;
                        }
                    },
                    static fn (string $key, array $replace): string => (string) $app->make('translator')->get('larena-licensing::licensing.alerts.' . $key, $replace),
                    static fn (): SiteDataAccess => $app->make(SiteDataAccess::class),
                    static function (string $name) use ($app): ?string {
                        try {
                            return (string) $app->make(\Illuminate\Contracts\Routing\UrlGenerator::class)->route($name, [], false);
                        } catch (\Throwable) {
                            return null;
                        }
                    },
                    static fn (int $days): string => (string) $app->make('translator')->choice('larena-licensing::licensing.alerts.days', $days),
                    static fn (): array => $app->make(SiteAddons::class)->list()['addons'],
                    static fn (string $key): string => (string) $app->make('translator')->get($key),
                ));
            });
        }
    }

    public function boot(): void
    {
        $this->loadTranslationsFrom(__DIR__ . '/../../resources/lang', 'larena-licensing');
        $this->publishes([__DIR__ . '/../../config/larena-licensing.php' => $this->app->configPath('larena-licensing.php')], 'larena-licensing-config');

        // `larena.licensing.write:<capability>[,<limit>[,<operation>]]` for the write routes of the packages that own the data.
        if ($this->app->bound('router') && method_exists($router = $this->app->make('router'), 'aliasMiddleware')) {
            $router->aliasMiddleware(LicensingWriteGuard::ALIAS, LicensingWriteGuard::class);
        }

        if ($this->app->runningInConsole()) {
            $this->commands([LicensingRefreshCommand::class, LicensingLoadCommand::class, LicensingStatusCommand::class,
                LicensingDeveloperKeyCommand::class, LicensingTrialCommand::class]);
        }

        // A key entered in the admin serves the update client too (downloads of closed addons), unless `.env` sets one.
        $config = $this->app->make(ConfigRepository::class);
        $siteKey = self::siteKey($this->app);
        if ($siteKey !== null && self::configuredKey($config) === null) {
            $config->set('update-client.site_key', $siteKey);
            $config->set(self::KEY_FROM_ADMIN, true);
        }

        // A daily refresh while the site has a site key or a developer key; without either there is nothing to ask.
        $at = $config->get('larena-licensing.refresh.daily_at', '04:17');
        if (($siteKey !== null || $this->app->make(DeveloperKeyStore::class)->has()) && class_exists(\Illuminate\Console\Scheduling\Schedule::class)) {
            $this->callAfterResolving(\Illuminate\Console\Scheduling\Schedule::class, static function (\Illuminate\Console\Scheduling\Schedule $schedule) use ($at): void {
                $schedule->command('larena:licensing:refresh')
                    ->dailyAt(is_string($at) && preg_match('/\A([01]\d|2[0-3]):[0-5]\d\z/D', $at) === 1 ? $at : '04:17')
                    ->withoutOverlapping();
            });
        }
    }

    /** The id of the request: the one it came with, else one made for it; a console run has its own. */
    private static function requestId(Application $app): string
    {
        $request = $app->bound('request') ? $app->make('request') : null;
        if (!$request instanceof \Illuminate\Http\Request) {
            return bin2hex(random_bytes(16));
        }
        $id = $request->attributes->get(self::REQUEST_ID) ?? $request->headers->get('X-Request-Id');
        $id = is_string($id) && preg_match('/\A[A-Za-z0-9-]{8,64}\z/D', $id) === 1 ? $id : bin2hex(random_bytes(16));
        $request->attributes->set(self::REQUEST_ID, $id);

        return $id;
    }

    /** Whether a package is installed in the running release (Composer's generated list). */
    private static function installed(string $package): bool
    {
        return class_exists(\Composer\InstalledVersions::class) && \Composer\InstalledVersions::isInstalled($package);
    }

    /** A kept file of the configuration, else `storage/app/larena/licensing/<file>`. */
    /** Where the addon list from the server is kept (`larena-licensing.addons_path`). */
    private static function addonsPath(Application $app): string
    {
        return self::path($app, 'addons_path', 'addons.json');
    }

    private static function path(Application $app, string $key, string $file): string
    {
        $path = $app->make(ConfigRepository::class)->get('larena-licensing.' . $key);

        return is_string($path) && $path !== '' ? $path : $app->storagePath('app/larena/licensing/' . $file);
    }

    /** The update sources with the site key: `$key` when given (a key just entered), else the site's own. */
    private static function source(Application $app, #[\SensitiveParameter] ?string $key): SnapshotSource
    {
        $config = $app->make(ConfigRepository::class);
        $sources = $config->get('update-client.sources', []);
        $download = (array) $config->get('update-client.download', []);

        return new SnapshotSource(
            array_values(array_filter(is_array($sources) ? $sources : [], 'is_string')),
            $key ?? self::siteKey($app),
            SnapshotSource::curl(),
            is_numeric($download['timeout'] ?? null) ? (int) $download['timeout'] : 60,
            is_numeric($download['connect_timeout'] ?? null) ? (int) $download['connect_timeout'] : 15,
        );
    }

    /** The site key of the configuration (`LARENA_UPDATE_SITE_KEY`), or null. */
    private static function configuredKey(ConfigRepository $config): ?string
    {
        $key = $config->get('update-client.site_key');
        if ($config->get(self::KEY_FROM_ADMIN) === true) {
            return null;
        }

        return is_string($key) && trim($key) !== '' ? trim($key) : null;
    }

    /** The site key: the configuration's, else the one entered in the admin; null without either. */
    private static function siteKey(Application $app): ?string
    {
        // A key entered just now is read from its file, not from the copy made at boot.
        return self::configuredKey($app->make(ConfigRepository::class)) ?? $app->make(SiteKeyStore::class)->read();
    }

    private static function product(ConfigRepository $config): string
    {
        $product = $config->get('larena-licensing.product');

        return is_string($product) && preg_match('/\A[a-z][a-z0-9-]{0,63}\z/D', trim($product)) === 1 ? trim($product) : 'larena';
    }

    /** The site's own configured address (never a request's Host header). */
    private static function siteHost(ConfigRepository $config): string
    {
        $url = $config->get('larena-licensing.site_url');
        $url = is_string($url) && trim($url) !== '' ? $url : (string) $config->get('app.url', '');
        $host = parse_url(trim($url), PHP_URL_HOST);

        return is_string($host) ? SnapshotVerifier::host(trim($host, '[]')) : '';
    }
}
