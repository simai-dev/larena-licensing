<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Larena\Licensing\Catalog\CapabilityCatalog;
use Larena\Licensing\Laravel\LicensingWriteGuard;
use Larena\Licensing\Site\FileSnapshotStore;
use Larena\Licensing\Site\LicensingAdminSignal;
use Larena\Licensing\Site\PlanDowngrades;
use Larena\Licensing\Site\RemovedAddons;
use Larena\Licensing\Site\SiteAddons;
use Larena\Licensing\Site\SiteDataAccess;
use Larena\Licensing\Site\SiteDataDecision;
use Larena\Licensing\Site\SiteDataReadOnly;
use Larena\Licensing\Site\SiteUsage;
use Larena\Licensing\Site\SnapshotSource;
use Larena\Licensing\Site\SnapshotStore;

require_once __DIR__ . '/../support/site-licensing-fixtures.php';

// Matrices 20 and 26 on the site: removing an addon keeps its data read-only until it is installed again; a lower
// plan keeps everything, warns through the grace period, then refuses creation and editing above the limit, while
// reading, deleting and export stay. Throwaway keys, files in a temporary folder; nothing real is called.
$catalog = CapabilityCatalog::shipped();
$fx = new SiteLicensingFixture();
$fx->key('larena-entitlement-test');
$voice = 'larena.capability.telephony.ai_voice_orchestration';
$storage = 'larena.capability.storage.base';

/** A site on `$now` with one snapshot, its own files and an installed-package switch. */
/** What the test switches: the installed packages, and whether a controller behind the middleware ran. */
final class DataAccessTestSite
{
    /** @var list<string> */
    public array $installed = [];

    public bool $reached = false;

    public function installed(string $package): bool
    {
        return in_array($package, $this->installed, true);
    }

    public function reached(): bool
    {
        return $this->reached;
    }
}
$site = new DataAccessTestSite();
$world = static function (array $fields, string $now) use ($fx, $catalog, $site): array {
    $folder = $fx->folder();
    $licensing = $fx->site($folder . '/snapshot.json', now: $now, free: $catalog->freeIds());
    $licensing->accept($fx->envelope('larena-entitlement-test', $fields + [
        'capabilities' => ['larena.capability.telephony.ai_voice_orchestration'],
        'issued_at' => '2026-11-25T10:00:00+00:00',
        'fresh_until' => '2027-01-25T10:00:00+00:00',
        'valid_until' => '2027-01-25T10:00:00+00:00',
    ]), SnapshotStore::REFRESH);
    $usage = new SiteUsage();
    $removed = new RemovedAddons($folder . '/removed-addons.json');
    $access = new SiteDataAccess($licensing, $catalog, $removed, new PlanDowngrades($folder . '/downgrades.json'), $usage,
        $site->installed(...), 30);

    return ['folder' => $folder, 'licensing' => $licensing, 'usage' => $usage, 'removed' => $removed, 'access' => $access];
};

// 1. Removing an addon keeps its data and makes it read-only.
$site->installed = ['larena/telephony'];
$w = $world([], '2026-11-26T12:00:00+00:00');
$data = $w['folder'] . '/telephony-records.json';
file_put_contents($data, '{"calls":[1,2,3]}');
check($w['access']->write($voice, SiteDataAccess::EDIT)->allowed, 'before removal the addon\'s data is editable');
$site->installed = [];
$functions = $w['access']->addonRemoved('larena/telephony', '1.4.0');
check(in_array($voice, $functions, true) && in_array('larena.capability.telephony.base', $functions, true), 'the marker names the package\'s functions');
$kept = $w['removed']->all()['larena/telephony'] ?? null;
check($kept !== null && $kept['data'] === 'kept' && $kept['version'] === '1.4.0' && $kept['removed_at'] === '2026-11-26T12:00:00+00:00',
    'the marker keeps «removed addon, data kept» with the date, package and version');
check(file_get_contents($data) === '{"calls":[1,2,3]}', 'removal keeps the addon\'s data');

// 2. Every write is refused after removal, on the server; reading and export stay.
foreach ([SiteDataAccess::CREATE, SiteDataAccess::EDIT, SiteDataAccess::DELETE, SiteDataAccess::WRITE] as $operation) {
    $decision = $w['access']->write($voice, $operation);
    check(!$decision->allowed && $decision->reasonCode === 'addon_removed' && $decision->mode === SiteDataDecision::READ_ONLY, 'removed addon: ' . $operation . ' is refused');
}
check(!$w['access']->write('larena.capability.telephony.base')->allowed, 'a free function of the removed package is read-only too');
check($w['access']->read($voice)->allowed && $w['access']->read($voice)->mode === SiteDataDecision::READ_ONLY, 'its data can be read');
check($w['access']->export($voice)->allowed, 'its data can be exported');
$refused = null;
try {
    $w['access']->assertWrite($voice, SiteDataAccess::EDIT);
} catch (SiteDataReadOnly $exception) {
    $refused = $exception->getMessage();
}
check($refused === 'addon_removed', 'assertWrite refuses before the write starts');
check($w['access']->write($storage, SiteDataAccess::CREATE)->allowed, 'other packages are not touched');
$signals = LicensingAdminSignal::forData($w['access']);
check(count($signals) === 1 && $signals[0]->id === 'licensing:addon-removed:larena.telephony' && $signals[0]->textKey === 'addon_removed'
    && $signals[0]->route === LicensingAdminSignal::ADDONS_ROUTE && $signals[0]->replace['date'] === '26.11.2026', 'the admin bar says the addon is removed, data kept read-only');

// The «Дополнения» list says so too, with its date.
$addons = new SiteAddons($w['licensing'], $catalog, static fn (): SnapshotSource => throw new RuntimeException('no network'),
    $w['folder'] . '/addons.json', $site->installed(...), null, $w['removed']);
$telephony = $addons->get('larena-telephony');
check($telephony !== null && $telephony['removed'] === true && $telephony['removed_at'] === '2026-11-26T12:00:00+00:00' && $telephony['installed'] === false,
    'the addon list marks the removed addon');

// The route middleware refuses the write before the controller: JSON 403, a form goes back with the words.
$translator = new class () implements \Illuminate\Contracts\Translation\Translator {
    /** @var array<string,string> */
    public array $lines = [];

    public function get($key, array $replace = [], $locale = null)
    {
        $line = $this->lines[$key] ?? $key;
        foreach ($replace as $name => $value) {
            $line = str_replace(':' . $name, (string) $value, $line);
        }

        return $line;
    }

    public function choice($key, $number, array $replace = [], $locale = null)
    {
        return $this->get($key, $replace);
    }

    public function getLocale()
    {
        return 'ru';
    }

    public function setLocale($locale)
    {
    }
};
$translator->lines['larena-licensing::licensing.data.addon_removed'] = 'Дополнение удалено — данные сохранены, только чтение.';
$guard = new LicensingWriteGuard($w['access'], $translator);
$next = static function () use ($site): string {
    $site->reached = true;

    return 'saved';
};
$post = Request::create('https://cms.example.com/admin/telephony/calls', 'POST', server: ['HTTP_ACCEPT' => 'application/json']);
$response = $guard->handle($post, $next, $voice);
check(!$site->reached() && $response->getStatusCode() === 403 && json_decode((string) $response->getContent(), true)['error'] === 'addon_removed'
    && str_starts_with(json_decode((string) $response->getContent(), true)['message'], 'Дополнение удалено'), 'the middleware refuses a write with 403 and the words');
check($guard->handle(Request::create('https://cms.example.com/admin/telephony/calls', 'GET'), $next, $voice) === 'saved' && $site->reached(), 'reading passes the middleware');
$site->reached = false;
$plain = $guard->handle(Request::create('https://cms.example.com/admin/telephony/calls/1', 'DELETE'), $next, $voice);
check(!$site->reached() && $plain->getStatusCode() === 403, 'deleting a removed addon\'s data is refused too');

// 3. Installing the addon again (same or newer version) brings editing back on the same data.
$site->installed = ['larena/telephony'];
check($w['access']->write($voice, SiteDataAccess::EDIT)->allowed, 'once installed again the data is editable even before the marker is cleared');
check($w['access']->addonInstalled('larena/telephony') && $w['removed']->all() === [], 'installing again takes the marker off');
check($w['access']->write($voice, SiteDataAccess::CREATE)->allowed && file_get_contents($data) === '{"calls":[1,2,3]}', 'editing is back on the same data');
check(LicensingAdminSignal::forData($w['access']) === [], 'and the admin bar has nothing to say');

// 4. A lower plan: within the grace period everything works with a warning.
$site->installed = [];
$w = $world(['limits' => ['storage.records' => 100]], '2026-11-26T12:00:00+00:00');
$count = 150;
$w['usage']->register('storage.records', static function () use (&$count): int {
    return $count;
});
$decision = $w['access']->write($storage, SiteDataAccess::CREATE, 'storage.records');
check($decision->allowed && $decision->reasonCode === 'plan_downgrade_grace' && $decision->mode === SiteDataDecision::GRACE
    && $decision->daysLeft === 30 && $decision->graceUntil?->format(DATE_ATOM) === '2026-12-26T12:00:00+00:00', 'downgrade within grace: allowed, 30 days left');
check($w['access']->write($storage, SiteDataAccess::EDIT, 'storage.records')->allowed, 'downgrade within grace: editing works');
$signals = LicensingAdminSignal::forData($w['access']);
check(count($signals) === 1 && $signals[0]->textKey === 'downgrade_grace' && $signals[0]->days === 30
    && $signals[0]->replace === ['limit' => 'storage.records', 'used' => '150', 'allowed' => '100', 'date' => '26.12.2026'], 'downgrade within grace: the admin warns «через N дней»');

// Ten days on, the grace still counts from the first sight.
$later = $world(['limits' => ['storage.records' => 100]], '2026-12-06T12:00:00+00:00');
$laterAccess = new SiteDataAccess($later['licensing'], $catalog, $later['removed'], new PlanDowngrades($w['folder'] . '/downgrades.json'), $w['usage'],
    static fn (string $package): bool => false, 30);
check($laterAccess->write($storage, SiteDataAccess::CREATE, 'storage.records')->daysLeft === 20, 'the grace period counts from the first sight');

// 5. After the grace period: creating and editing above the limit are refused; reading, deleting and export stay.
$after = $world(['limits' => ['storage.records' => 100]], '2026-12-27T12:00:00+00:00');
$afterAccess = new SiteDataAccess($after['licensing'], $catalog, $after['removed'], new PlanDowngrades($w['folder'] . '/downgrades.json'), $w['usage'],
    static fn (string $package): bool => false, 30);
foreach ([SiteDataAccess::CREATE, SiteDataAccess::EDIT, SiteDataAccess::WRITE] as $operation) {
    $decision = $afterAccess->write($storage, $operation, 'storage.records');
    check(!$decision->allowed && $decision->reasonCode === 'plan_limit_exceeded' && $decision->mode === SiteDataDecision::READ_ONLY
        && $decision->used === 150 && $decision->allowedCount === 100, 'after grace: ' . $operation . ' above the limit is refused');
}
check($afterAccess->write($storage, SiteDataAccess::DELETE, 'storage.records')->allowed, 'after grace: deleting stays, to come back within the limit');
check($afterAccess->read($storage)->allowed && $afterAccess->export($storage)->allowed, 'after grace: reading and export stay');
$signals = LicensingAdminSignal::forData($afterAccess);
check(count($signals) === 1 && $signals[0]->textKey === 'downgrade_read_only', 'after grace: the admin says read-only above the limit');
$translator->lines['larena-licensing::licensing.data.plan_limit_exceeded'] = 'Тариф понижен: сверх лимита — только чтение (:used из :allowed).';
$afterGuard = new LicensingWriteGuard($afterAccess, $translator);
$site->reached = false;
$response = $afterGuard->handle(Request::create('https://cms.example.com/admin/storage/items', 'POST', server: ['HTTP_ACCEPT' => 'application/json']), $next, $storage, 'storage.records');
check(!$site->reached() && $response->getStatusCode() === 403 && json_decode((string) $response->getContent(), true)['message'] === 'Тариф понижен: сверх лимита — только чтение (150 из 100).',
    'the middleware refuses a write above the limit after grace');
check($afterGuard->handle(Request::create('https://cms.example.com/admin/storage/items/export', 'GET'), $next, $storage, 'storage.records') === 'saved', 'reading passes');

// Back within the limit: editing returns; at the limit one more is refused, without a grace period.
$count = 100;
check($afterAccess->write($storage, SiteDataAccess::EDIT, 'storage.records')->allowed, 'within the limit editing is back');
$decision = $afterAccess->write($storage, SiteDataAccess::CREATE, 'storage.records');
check(!$decision->allowed && $decision->reasonCode === 'plan_limit_reached' && $decision->mode === SiteDataDecision::EDIT, 'at the limit one more is refused');
check((new PlanDowngrades($w['folder'] . '/downgrades.json'))->all() === [] && LicensingAdminSignal::forData($afterAccess) === [], 'back within the limit the downgrade is over');
$count = 99;
check($afterAccess->write($storage, SiteDataAccess::CREATE, 'storage.records')->allowed, 'below the limit creating works');
// A later downgrade starts a new grace period.
$count = 120;
check($afterAccess->write($storage, SiteDataAccess::CREATE, 'storage.records')->reasonCode === 'plan_downgrade_grace', 'a new downgrade starts a new grace period');

// Larena Server's `downgraded_at`: the grace period starts there, not at the first sight; a later one restarts it.
$atFolder = $fx->folder();
$atUsage = new SiteUsage();
$atUsage->register('storage.records', static fn (): int => 150);
$downgraded = static function (string $at, string $now) use ($fx, $catalog, $atFolder, $atUsage): SiteDataAccess {
    $licensing = $fx->site($fx->folder() . '/snapshot.json', now: $now, free: $catalog->freeIds());
    $licensing->accept($fx->envelope('larena-entitlement-test', [
        'capabilities' => [], 'limits' => ['storage.records' => 100], 'downgraded_at' => $at,
        'issued_at' => '2026-11-25T10:00:00+00:00', 'fresh_until' => '2027-03-25T10:00:00+00:00', 'valid_until' => '2027-03-25T10:00:00+00:00',
    ]), SnapshotStore::REFRESH);

    return new SiteDataAccess($licensing, $catalog, new RemovedAddons($atFolder . '/removed.json'), new PlanDowngrades($atFolder . '/downgrades.json'),
        $atUsage, static fn (string $package): bool => false, 30);
};
// First seen on 2026-12-20, but the server says the downgrade happened on 2026-11-10: 30 days from then are over.
$decision = $downgraded('2026-11-10T09:00:00+00:00', '2026-12-20T12:00:00+00:00')->write($storage, SiteDataAccess::EDIT, 'storage.records');
check(!$decision->allowed && $decision->reasonCode === 'plan_limit_exceeded' && $decision->graceUntil?->format(DATE_ATOM) === '2026-12-10T09:00:00+00:00',
    'downgraded_at starts the grace period, not the first sight');
check((new PlanDowngrades($atFolder . '/downgrades.json'))->all()['storage.records']['since'] === '2026-12-20T12:00:00+00:00', 'the first sight is still kept');
$decision = $downgraded('2026-12-15T09:00:00+00:00', '2026-12-20T12:00:00+00:00')->write($storage, SiteDataAccess::EDIT, 'storage.records');
check($decision->allowed && $decision->reasonCode === 'plan_downgrade_grace' && $decision->graceUntil?->format(DATE_ATOM) === '2027-01-14T09:00:00+00:00'
    && $decision->daysLeft === 25, 'a later downgraded_at restarts the grace period');
// Without downgraded_at the first sight counts (the new downgrade above was first seen on 2026-12-27).
check($afterAccess->write($storage, SiteDataAccess::EDIT, 'storage.records')->graceUntil?->format(DATE_ATOM) === '2027-01-26T12:00:00+00:00',
    'without downgraded_at the first sight counts');
check(refusal(static fn () => $fx->site($fx->folder() . '/snapshot.json')->accept($fx->envelope('larena-entitlement-test', ['downgraded_at' => '2026-11-10']), SnapshotStore::REFRESH))
    === 'licensing_snapshot_malformed', 'downgraded_at must be a date with its offset');

// A limit the snapshot does not name, a counter that fails, a test address: nothing is limited.
check($afterAccess->write($storage, SiteDataAccess::CREATE, 'access.users', 10_000)->allowed, 'a limit the snapshot does not name is not limited');
$w['usage']->register('core.sites', static fn (): int => throw new RuntimeException('down'));
check($afterAccess->write($storage, SiteDataAccess::CREATE, 'core.sites')->allowed, 'a failing counter refuses nothing');
$dev = $fx->site($fx->folder() . '/snapshot.json', 'shop.test', free: $catalog->freeIds());
$devAccess = new SiteDataAccess($dev, $catalog, new RemovedAddons($fx->folder() . '/r.json'), new PlanDowngrades($fx->folder() . '/d.json'), $w['usage'],
    static fn (string $package): bool => true, 30);
check($devAccess->write($storage, SiteDataAccess::CREATE, 'storage.records', 1_000_000)->allowed, 'a test address has no limits');

// The snapshot's `limits` is checked like the rest of it.
$bad = $fx->site($fx->folder() . '/snapshot.json');
check(refusal(static fn () => $bad->accept($fx->envelope('larena-entitlement-test', ['limits' => ['storage.records' => -1]]), SnapshotStore::REFRESH)) === 'licensing_snapshot_malformed',
    'a negative limit is refused');
check(refusal(static fn () => $bad->accept($fx->envelope('larena-entitlement-test', ['limits' => [100]]), SnapshotStore::REFRESH)) === 'licensing_snapshot_malformed',
    'limits must name their ids');
check($bad->limit('storage.records') === null, 'without an accepted snapshot nothing is limited here (the capability decides)');

// A licence that does not hold the function: its data is read-only, export stays.
$plain = $world([], '2026-11-26T12:00:00+00:00');
$decision = $plain['access']->write('larena.capability.telephony.enterprise_operations', SiteDataAccess::EDIT);
check(!$decision->allowed && $decision->reasonCode === 'capability_not_entitled' && $plain['access']->export('larena.capability.telephony.enterprise_operations')->allowed,
    'a function the licence does not hold: write refused, export allowed');

echo "SiteDataAccessTest passed.\n";
