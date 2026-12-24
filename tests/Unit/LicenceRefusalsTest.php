<?php

declare(strict_types=1);

use Larena\Licensing\Catalog\CapabilityCatalog;
use Larena\Licensing\Laravel\Console\LicensingRefreshCommand;
use Larena\Licensing\Site\DeveloperKeyAccess;
use Larena\Licensing\Site\DeveloperKeyStore;
use Larena\Licensing\Site\FileSnapshotStore;
use Larena\Licensing\Site\LicenceRefusals;
use Larena\Licensing\Site\PlanDowngrades;
use Larena\Licensing\Site\RemovedAddons;
use Larena\Licensing\Site\SiteCoupon;
use Larena\Licensing\Site\SiteDataAccess;
use Larena\Licensing\Site\SiteDeveloperKey;
use Larena\Licensing\Site\SiteKeyStore;
use Larena\Licensing\Site\SiteLicence;
use Larena\Licensing\Site\SiteLicensing;
use Larena\Licensing\Site\SiteUsage;
use Larena\Licensing\Site\SnapshotSource;
use Larena\Licensing\Site\SnapshotVerifier;
use Larena\Licensing\Site\TestAddresses;
use Larena\Licensing\Site\TrustedKeys;

require_once __DIR__ . '/../support/site-licensing-fixtures.php';

// Why the site last did not get its licence: a coupon is sent only after an ordinary refresh was accepted, every refusal
// has its own words and one line in the log, «Лицензия» shows the last one until an answer is accepted, and a test
// address shows its kept licence without deciding by it. A fake update server with throwaway keys.
$fx = new SiteLicensingFixture();
$key = 'larena-entitlement-test';
$fx->key($key);
$forger = new SiteLicensingFixture();
$forger->key($key);
$capability = 'telephony.ai_voice';
$siteKey = 'site-key-' . bin2hex(random_bytes(12));
$couponCode = 'LARENA-2026-SECRET';
$confirmation = 'cc_0123456789abcdef0123';

/**
 * What the closures below wrote meanwhile: read through a call, as the analyser takes a list they fill for the empty one.
 *
 * @param array<array-key, mixed> $what
 * @return array<array-key, mixed>
 */
function seen(array $what): array
{
    return $what;
}

$log = [];
/** @param array<string,string>|null $keys the trusted keys, the fixture's own by default */
$site = static function (string $folder, ?array $keys = null, string $host = 'cms.example.com', array $revoked = []) use ($fx, &$log): SiteLicensing {
    return new SiteLicensing(new SnapshotVerifier(TrustedKeys::from([$keys ?? $fx->public], [$revoked]), 'larena'), new FileSnapshotStore($folder . '/snapshot.json'),
        new TestAddresses(), $host, [], static fn (): DateTimeImmutable => new DateTimeImmutable('2026-11-25T12:00:00+00:00'),
        new LicenceRefusals($folder . '/last-refusal.json', static function (array $line) use (&$log): void {
            $log[] = $line;
        }));
};
$asked = [];
/** @var array<string, array{0: int, 1: string}> $answers path => status and body */
$answers = [];
$transport = static function (string $url) use (&$asked, &$answers): array {
    $path = (string) strrchr($url, '/');
    $asked[] = $path;

    return $answers[$path] ?? throw new RuntimeException('connection refused');
};
$source = static fn (?string $given = null): SnapshotSource => new SnapshotSource(['https://updates.example.com/r/larena'], $given ?? $siteKey, $transport);
$redeem = static fn (SiteLicensing $licensing) => (new SiteCoupon($licensing, static fn (): SnapshotSource => $source()))->redeem($couponCode, $confirmation);
$licence = static fn (SiteLicensing $licensing, string $folder): SiteLicence => new SiteLicence($licensing, new SiteKeyStore($folder . '/site-key'), $source, $siteKey);
$envelope = static fn (string $issued, array $fields = []): string => $fx->envelope($key, $fields + ['issued_at' => $issued, 'licence_until' => '2027-11-25T00:00:00+00:00']);

// --- An unknown key: the coupon never leaves the site, whatever brings the refresh down.
$good = $envelope('2026-11-25T11:00:00+00:00');
$twisted = json_encode(['signature' => '{"key_id":"' . $key . '"}'] + json_decode($good, true), JSON_THROW_ON_ERROR);
$unsent = [
    // what the refresh meets => trusted keys, revoked ids, answer (null: no connection), code, who refused
    'unknown key' => [[], [], [200, $good], 'licensing_key_unknown', 'site'],
    'revoked key' => [null, [$key], [200, $good], 'licensing_key_revoked', 'site'],
    'another signature' => [null, [], [200, $forger->envelope($key)], 'licensing_signature_invalid', 'site'],
    'a broken signature' => [null, [], [200, $twisted], 'licensing_signature_malformed', 'site'],
    'another address' => [null, [], [200, $envelope('2026-11-25T11:00:00+00:00', ['site_hosts' => ['other.example.com']])], 'licensing_snapshot_other_site', 'site'],
    'from the future' => [null, [], [200, $envelope('2026-11-25T13:00:00+00:00')], 'licensing_snapshot_from_future', 'site'],
    'not an envelope' => [null, [], [200, 'oops'], 'licensing_snapshot_malformed', 'site'],
    'no connection' => [null, [], null, 'licensing_refresh_failed', 'no_answer'],
    'a server error' => [null, [], [503, 'oops'], 'licensing_refresh_failed', 'no_answer'],
    'the site key refused' => [null, [], [401, '{"error":"site_key_unknown"}'], 'licensing_refresh_refused', 'server'],
    'the server refused the signature' => [null, [], [503, '{"error":"license_signature_invalid"}'], 'license_signature_invalid', 'server'],
];
foreach ($unsent as $what => [$keys, $revoked, $answer, $code, $by]) {
    $folder = $fx->folder();
    $licensing = $site($folder, $keys, revoked: $revoked);
    [$log, $asked, $answers] = [[], [], array_filter(['/entitlement' => $answer, '/coupon' => [200, $good]])];
    $result = $redeem($licensing);
    check(!$result->done && $result->reasonCode === 'coupon_not_sent' && $result->detail === $code, "{$what}: not sent, got {$result->reasonCode} {$result->detail}");
    check(seen($asked) === ['/entitlement'], "{$what}: the coupon does not leave the site");
    check(seen($log) === [['operation' => 'coupon_check_before_redeem', 'reason' => $code, 'refused_by' => $by]], "{$what}: one line in the log with the code: " . json_encode($log));
    check($licence($licensing, $folder)->overview()['refusal'] === ['code' => $code, 'by' => $by, 'at' => '2026-11-25T12:00:00+00:00'], "{$what}: remembered");
    check(!is_file($folder . '/snapshot.json') && !$licensing->allows($capability), "{$what}: nothing is kept or opened");
}
// The store: a folder that cannot be written, a link in place of the snapshot.
$folder = $fx->folder();
symlink($folder . '/elsewhere', $folder . '/snapshot.json');
[$log, $asked, $answers] = [[], [], ['/entitlement' => [200, $good], '/coupon' => [200, $good]]];
$result = $redeem($site($folder));
check($result->reasonCode === 'coupon_not_sent' && $result->detail === 'licensing_store_unwritable' && seen($asked) === ['/entitlement'], 'a store that cannot be written: not sent');
unlink($folder . '/snapshot.json');
$folder = $fx->folder();
file_put_contents($folder . '/file', '');
$blocked = $site($folder . '/file');
$result = $redeem($blocked);
check($result->reasonCode === 'coupon_not_sent' && $result->detail === 'licensing_store_unwritable' && $blocked->lastRefusal() === null,
    'the refusal cannot be written either: the action is still the refusal');

// --- A site without a licence passes: the signed answer `missing` is accepted, then the coupon goes.
$folder = $fx->folder();
$licensing = $site($folder);
[$log, $asked] = [[], []];
$answers = ['/entitlement' => [200, $envelope('2026-11-25T11:00:00+00:00', ['status' => 'missing', 'capabilities' => []])], '/coupon' => [200, $envelope('2026-11-25T11:10:00+00:00')]];
$result = $redeem($licensing);
check($result->done && seen($asked) === ['/entitlement', '/coupon'] && seen($log) === [] && $licensing->allows($capability), 'no licence yet: the coupon is redeemed');

// --- The coupon was sent and its answer not taken: maybe spent, the code said, remembered and logged; then an ordinary
// refresh brings the new term without a second redemption.
$sent = [
    'another signature' => [[200, $forger->envelope($key, ['issued_at' => '2026-11-25T11:30:00+00:00'])], 'coupon_answer_refused', 'licensing_signature_invalid', 'site', true],
    'older than kept' => [[200, $envelope('2026-11-25T10:00:00+00:00')], 'coupon_answer_refused', 'licensing_snapshot_older_than_kept', 'site', true],
    'the server refused the signature' => [[503, '{"error":"license_signature_invalid"}'], 'coupon_answer_refused', 'license_signature_invalid', 'server', true],
    'no answer' => [null, 'coupon_redeem_unanswered', '', 'no_answer', false],
    'a code the site does not know' => [[409, '{"error":"coupon_region_closed"}'], 'coupon_redeem_refused_code', 'coupon_region_closed', 'server', false],
    'a refusal without a code' => [[409, '{"error":"No more"}'], 'coupon_redeem_refused', '', 'server', false],
];
foreach ($sent as $what => [$answer, $reason, $detail, $by, $kept]) {
    $folder = $fx->folder();
    $licensing = $site($folder);
    [$log, $asked, $answers] = [[], [], array_filter(['/entitlement' => [200, $good], '/coupon' => $answer])];
    $result = $redeem($licensing);
    check(!$result->done && $result->reasonCode === $reason && $result->detail === $detail && in_array($reason, seen(SiteCoupon::MAYBE_SPENT), true), "{$what}: maybe spent, got {$result->reasonCode} {$result->detail}");
    $code = $detail !== '' ? $detail : $reason;
    check(seen($log) === [['operation' => 'coupon_redeem', 'reason' => $code, 'refused_by' => $by]], "{$what}: one line in the log: " . json_encode($log));
    check(($licensing->lastRefusal()['code'] ?? null) === ($kept ? $code : null), "{$what}: what the licence page shows");
    $written = (string) @file_get_contents($folder . '/last-refusal.json') . json_encode([$log, $result->toArray()], JSON_THROW_ON_ERROR);
    check(!str_contains($written, $couponCode) && !str_contains($written, $confirmation) && !str_contains($written, $siteKey) && !str_contains($written, 'entitlement'),
        "{$what}: no coupon, confirmation, key or answer in the file, the log or the result");
    [$asked, $answers['/entitlement']] = [[], [200, $envelope('2026-11-25T11:40:00+00:00', ['licence_until' => '2028-11-25T00:00:00+00:00'])]];
    check($licence($licensing, $folder)->refresh()->done && seen($asked) === ['/entitlement'], "{$what}: an ordinary refresh, no second redemption");
    $view = $licence($licensing, $folder)->overview();
    check($view['licence_until'] === '2028-11-25T00:00:00+00:00' && $view['refusal'] === null && !is_file($folder . '/last-refusal.json'), "{$what}: the new term, no refusal any more");
}

// --- «Лицензия» on an ordinary address without the key: the refresh is refused and the page has the reason; the key
// added, the refresh passes and the reason is gone. An installation without the file works as before.
$folder = $fx->folder();
$answers = ['/entitlement' => [200, $good]];
$licensing = $site($folder, []);
check($licence($licensing, $folder)->overview()['refusal'] === null, 'nothing refused yet');
$result = $licence($licensing, $folder)->refresh();
$view = $licence($licensing, $folder)->overview();
check($result->reasonCode === 'licensing_snapshot_refused' && $view['reason_code'] === 'snapshot_missing' && $view['refusal']['code'] === 'licensing_key_unknown', 'the page has the reason');
$fixed = $site($folder);
check($licence($fixed, $folder)->overview()['refusal']['code'] === 'licensing_key_unknown' && $licence($fixed, $folder)->refresh()->done
    && seen($licence($fixed, $folder)->overview())['refusal'] === null, 'the key added and refreshed: no reason');
file_put_contents($folder . '/last-refusal.json', '{"schema":"larena.licensing-last-refusal","code":"<b>","at":"now"}');
check($fixed->lastRefusal() === null, 'a damaged file says nothing');
$folder = $fx->folder();
$asked = [];
$noKey = new SiteLicence($licensing = $site($folder), new SiteKeyStore($folder . '/site-key'), static fn (?string $given): SnapshotSource => new SnapshotSource(['https://updates.example.com/r/larena'], $given, $transport), null);
check($noKey->refresh()->reasonCode === 'licensing_site_key_missing' && seen($asked) === [] && $licensing->lastRefusal() === null, 'no site key: nobody refused');
// A log that cannot be written changes nothing.
$mute = new LicenceRefusals($folder . '/last-refusal.json', static fn (array $line) => throw new RuntimeException('disk full'));
$mute->log('licence_refresh', 'licensing_key_unknown');

// --- `larena:licensing:refresh`: exit code 1 comes with the code, printed and in the log, once; the developer key's too.
/** @return array{0:int, 1:string} */
$command = static function (SiteLicensing $licensing, string $folder) use ($source, $fx): array {
    $keys = new DeveloperKeyStore($folder . '/developer-key');
    $access = new DeveloperKeyAccess(TrustedKeys::from([$fx->public]), 'larena', $keys, $folder . '/developer-access.json');
    $app = new class extends Illuminate\Container\Container {
        public function runningUnitTests(): bool
        {
            return true;
        }
    };
    $app->instance(SiteLicensing::class, $licensing);
    $app->instance(SnapshotSource::class, $source());
    $app->instance(SiteDeveloperKey::class, new SiteDeveloperKey($access, $keys, static fn (): SnapshotSource => $source(), $licensing));
    $app->instance(SiteDataAccess::class, new SiteDataAccess($licensing, CapabilityCatalog::shipped(), new RemovedAddons($folder . '/removed-addons.json'),
        new PlanDowngrades($folder . '/downgrades.json'), new SiteUsage(), static fn (string $package): bool => false));
    $cli = new LicensingRefreshCommand();
    $cli->setLaravel($app);
    $out = new Symfony\Component\Console\Output\BufferedOutput();

    return [$cli->run(new Symfony\Component\Console\Input\ArrayInput([]), $out), $out->fetch()];
};
$folder = $fx->folder();
[$log, $answers] = [[], ['/entitlement' => [200, $good]]];
[$exit, $printed] = $command($licensing = $site($folder, []), $folder);
check($exit === 1 && str_contains($printed, 'licensing_refresh_refused_snapshot: licensing_key_unknown'), 'the daily refresh prints the code: ' . $printed);
check(seen($log) === [['operation' => 'licence_refresh', 'reason' => 'licensing_key_unknown', 'refused_by' => 'site']] && $licensing->lastRefusal()['code'] === 'licensing_key_unknown', 'the same code in the log and on the page');
[$log, $answers] = [[], ['/entitlement' => [401, '']]];
[$exit, $printed] = $command($site($folder), $folder);
check($exit === 1 && str_contains($printed, 'licensing_refresh_refused') && seen($log) === [['operation' => 'licence_refresh', 'reason' => 'licensing_refresh_refused', 'refused_by' => 'server']], 'a refusal of the server is told apart');
[$log, $answers] = [[], ['/entitlement' => [200, $good]]];
[$exit] = $command($licensing = $site($folder), $folder);
check($exit === 0 && seen($log) === [] && $licensing->lastRefusal() === null, 'accepted: nothing to say');
(new DeveloperKeyStore($folder . '/developer-key'))->save('ldk_' . str_repeat('a', 48));
$answers['/developer'] = [409, '{"error":"developer_key_revoked"}'];
[$exit, $printed] = $command($site($folder), $folder);
check($exit === 1 && seen($log) === [['operation' => 'developer_access_refresh', 'reason' => 'developer_key_revoked', 'refused_by' => 'server']], 'the developer key: its code in the log: ' . $printed . json_encode($log));

// --- A test address: the kept licence is shown after the same checks; no decision changes in any of the cases.
$cases = [
    'a good one' => [$envelope('2026-11-25T11:00:00+00:00', ['capabilities' => ['update.install'], 'limits' => ['storage.records' => 1], 'updates_until' => ['*' => '2026-01-01T00:00:00+00:00']]), null],
    'none' => [null, 'snapshot_missing'],
    'a foreign signature' => [$forger->envelope($key, ['licence_until' => '2027-11-25T00:00:00+00:00']), 'licensing_signature_invalid'],
    'another address' => [$envelope('2026-11-25T11:00:00+00:00', ['site_hosts' => ['other.example.com']]), 'licensing_snapshot_other_site'],
];
foreach ($cases as $what => [$text, $reason]) {
    $folder = $fx->folder();
    if ($text !== null) {
        (new FileSnapshotStore($folder . '/snapshot.json'))->keep(SnapshotVerifier::envelope($text), 'refresh', new DateTimeImmutable('2026-11-25T11:30:00+00:00'));
    }
    $licensing = $site($folder, host: 'larena.test');
    $view = $licence($licensing, $folder)->overview();
    check($view['kept']['reason_code'] === $reason && $view['kept']['licence_until'] === ($reason === null ? '2027-11-25T00:00:00+00:00' : null)
        && $view['kept']['issued_at'] === ($reason === null ? '2026-11-25T11:00:00+00:00' : null), "a test address, {$what}: shown as " . json_encode($view['kept']));
    $status = $licensing->status();
    check($status->state->value === 'development' && $status->snapshot === null && $view['state'] === 'development' && $view['licence_until'] === null && $view['updates_ended'] === [], "a test address, {$what}: the state is untouched");
    check($licensing->allows($capability) && $licensing->allowsUpdate('larena/chat', new DateTimeImmutable('2030-01-01'))->allowed && $licensing->limit('storage.records') === null
        && $licensing->now() == new DateTimeImmutable('2026-11-25T12:00:00+00:00'), "a test address, {$what}: functions, updates and limits as before");
}
$folder = $fx->folder();
check($licence($site($folder), $folder)->overview()['kept'] === null, 'an ordinary address decides by its snapshot and needs no second reading');

// --- Words of its own for every code, in both languages, without codes in them.
foreach (['ru', 'en'] as $locale) {
    $words = (require dirname(__DIR__, 2) . '/resources/lang/' . $locale . '/licensing.php')['licence'];
    $said = $words['refusals'];
    foreach ([...LicenceRefusals::SAID, 'other'] as $code) {
        check(is_string($said[$code] ?? null) && $said[$code] !== '' && !str_contains($said[$code], '_'), $locale . ' words for ' . $code);
    }
    check(count(array_unique($said)) === count(LicenceRefusals::SAID) + 1, $locale . ': every code has its own words');
    foreach (['coupon_not_sent', 'coupon_answer_refused'] as $reason) {
        check(str_contains($words['reasons'][$reason], ':detail'), $locale . ': the reason is said in ' . $reason);
    }
}

echo "LicenceRefusalsTest passed\n";
