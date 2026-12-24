<?php

declare(strict_types=1);

use Larena\Licensing\Catalog\CapabilityCatalog;
use Larena\Licensing\Site\LicensingAdminSignal;
use Larena\Licensing\Site\SiteAddons;
use Larena\Licensing\Site\SiteCoupon;
use Larena\Licensing\Site\SiteKeyStore;
use Larena\Licensing\Site\SiteLicence;
use Larena\Licensing\Site\SnapshotSource;

require_once __DIR__ . '/../support/site-licensing-fixtures.php';

// «Лицензия и обновления» in the admin, the licensing side: the site key kept and never shown, «Обновить сейчас», a
// snapshot file, a coupon (Larena Server's shape of 2026-11-26) and the addon list, all against a fake update server
// with throwaway keys. Nothing real is called.
$root = dirname(__DIR__, 2);
$catalog = CapabilityCatalog::shipped();
$fx = new SiteLicensingFixture();
$fx->key('larena-entitlement-test');
$forger = new SiteLicensingFixture();
$forger->key('larena-entitlement-test');
$key = 'larena-entitlement-test';
$chat = 'larena.capability.chat.base';
$docara = 'larena.capability.docara.base';
$siteKey = 'site-key-' . bin2hex(random_bytes(12));

/** A fake update server: records each request (url, headers, body) and answers by path. */
final class FakeLicenceServer
{
    /** @var list<array{url:string, headers:array<string,string>, body:?string}> */
    public array $requests = [];

    /** @var array<string, array{0:int,1:string}> path suffix => answer */
    public array $answers = [];

    public bool $down = false;

    /** The refresh before a coupon is spent: answered with this, apart from what is under test and out of the log. */
    public ?string $refreshed = null;

    /** @return list<array{url:string, headers:array<string,string>, body:?string}> what was asked since the last reset */
    public function log(): array
    {
        return $this->requests;
    }

    public function reset(): void
    {
        $this->requests = [];
    }

    /** @return array{0:int,1:string} */
    public function take(string $url, array $headers, ?string $body): array
    {
        if ($this->refreshed !== null && str_ends_with($url, '/entitlement')) {
            return [200, $this->refreshed];
        }
        $this->requests[] = ['url' => $url, 'headers' => $headers, 'body' => $body];
        if ($this->down) {
            throw new RuntimeException('connection refused');
        }
        foreach ($this->answers as $suffix => $answer) {
            if (str_ends_with($url, $suffix)) {
                return $answer;
            }
        }

        return [404, '{"error":"not_found"}'];
    }
}

$server = new FakeLicenceServer();
$transport = static fn (string $url, array $headers, int $timeout, int $connect, int $limit, ?string $body = null): array => $server->take($url, $headers, $body);
$source = static fn (?string $siteKeyGiven, array $sources = ['https://github.com/simai/larena', 'https://updates.example.com/r/larena/stable'])
    => new SnapshotSource($sources, $siteKeyGiven, $transport);

// --- The site key store: 0600, never printed, a link refused, a malformed key refused.
$folder = $fx->folder();
$keys = new SiteKeyStore($folder . '/site-key');
check(!$keys->has() && $keys->read() === null, 'no key at first');
$keys->save('  ' . $siteKey . "\n");
check($keys->read() === $siteKey, 'the key is kept trimmed');
check((fileperms($folder . '/site-key') & 0777) === 0600, 'the key file is 0600');
check(!str_contains(print_r($keys, true), $siteKey) && !str_contains(var_export((array) $keys->__debugInfo(), true), $siteKey), 'the store never prints the key');
foreach (['short', 'has space inside', str_repeat('x', 4097)] as $bad) {
    $code = null;
    try {
        $keys->save($bad);
    } catch (RuntimeException $failure) {
        $code = $failure->getMessage();
    }
    check($code === 'licensing_site_key_invalid', 'a malformed key is refused: ' . substr($bad, 0, 10));
}
check($keys->read() === $siteKey, 'a refused key leaves the kept one');
$linked = $fx->folder();
symlink($folder . '/site-key', $linked . '/site-key');
check((new SiteKeyStore($linked . '/site-key'))->read() === null, 'a link in place of the key file is not read');
$code = null;
try {
    (new SiteKeyStore($linked . '/site-key'))->save($siteKey);
} catch (RuntimeException $failure) {
    $code = $failure->getMessage();
}
check($code === 'licensing_site_key_unwritable', 'a link in place of the key file is not written through');
unlink($linked . '/site-key');

// --- The licence: refresh, key entry, file load.
$siteFolder = $fx->folder();
$licensing = $fx->site($siteFolder . '/snapshot.json');
$siteKeys = new SiteKeyStore($siteFolder . '/site-key');
$licence = new SiteLicence($licensing, $siteKeys, static fn (?string $given) => $source($given ?? $siteKeys->read()), null);
$view = $licence->overview();
check($view['state'] === 'missing' && $view['key_set'] === false && $view['key_source'] === null, 'no snapshot and no key at first');
$result = $licence->refresh();
check(!$result->done && $result->reasonCode === 'licensing_site_key_missing' && $server->log() === [], 'refresh without a key asks nothing');

$good = $fx->envelope($key, ['capabilities' => [$chat], 'issued_at' => '2026-11-25T11:00:00+00:00', 'valid_until' => '2026-11-26T11:00:00+00:00',
    'licence_until' => '2027-11-25T00:00:00+00:00', 'updates_until' => ['*' => '2027-11-25T00:00:00+00:00', 'larena/chat' => '2027-06-01T00:00:00+00:00']]);
$server->answers = ['/entitlement' => [200, $good]];
$result = $licence->enterKey($siteKey);
check($result->done && $result->reasonCode === 'site_key_saved', 'a key entered is kept and the licence fetched with it');
check(count($server->log()) === 1 && $server->log()[0]['url'] === 'https://updates.example.com/r/larena/stable/entitlement', 'only the update server is asked, not github');
check($server->log()[0]['headers']['Authorization'] === 'Bearer ' . $siteKey, 'the new key goes as Bearer');
$view = $licence->overview();
check($view['state'] === 'active' && $view['key_set'] && $view['key_source'] === SiteLicence::KEY_STORED, 'active with a stored key');
check($view['licence_until'] === '2027-11-25T00:00:00+00:00' && $view['updates_until']['larena/chat'] === '2027-06-01T00:00:00+00:00', 'licence and update dates');
check(!str_contains(json_encode($view, JSON_THROW_ON_ERROR), $siteKey) && !str_contains(json_encode($result->toArray(), JSON_THROW_ON_ERROR), $siteKey), 'the key is never shown');

$server->reset();
$server->answers = ['/entitlement' => [401, '{"error":"site_key_unknown"}']];
$result = $licence->refresh();
check(!$result->done && $result->reasonCode === 'licensing_refresh_refused' && $licence->overview()['state'] === 'active', 'a refused refresh keeps the last good snapshot');
$server->down = true;
check($licence->refresh()->reasonCode === 'licensing_refresh_failed', 'a server down: refresh failed');
$server->down = false;
$server->answers = ['/entitlement' => [200, $forger->envelope($key, ['issued_at' => '2026-11-25T11:30:00+00:00'])]];
$result = $licence->refresh();
check(!$result->done && $result->reasonCode === 'licensing_snapshot_refused' && $result->detail === 'licensing_signature_invalid', 'a forged answer is refused with the verifier code');

// A key in the configuration wins: the admin cannot replace it.
$configured = new SiteLicence($licensing, $siteKeys, static fn (?string $given) => $source($given), 'env-key-' . bin2hex(random_bytes(8)));
check($configured->overview()['key_source'] === SiteLicence::KEY_FROM_CONFIG, 'the configuration key is named as such');
check($configured->enterKey('another-key-123')->reasonCode === 'licensing_site_key_from_config' && $siteKeys->read() === $siteKey, 'a configured key is not replaced');
// A malformed key is not kept; a key with no update server is kept but not checked.
check($licence->enterKey('bad key')->reasonCode === 'licensing_site_key_invalid' && $siteKeys->read() === $siteKey, 'a malformed key is not kept');
$offline = new SiteLicence($licensing, $siteKeys, static fn (?string $given) => $source($given, ['https://github.com/simai/larena']), null);
$second = 'site-key-' . bin2hex(random_bytes(12));
check($offline->enterKey($second)->reasonCode === 'site_key_saved_not_checked' && $siteKeys->read() === $second, 'a key without an update server is kept, not checked');
$siteKeys->save($siteKey);

// A file for a closed network: must name this site, verifies, is newer than the kept one.
$fileSite = $fx->site($fx->folder() . '/snapshot.json');
$fileLicence = new SiteLicence($fileSite, new SiteKeyStore($fx->folder() . '/site-key'), static fn (?string $given) => $source($given), null);
check($fileLicence->load('')->reasonCode === 'licensing_file_unreadable', 'an empty file is refused');
$unbound = $fx->envelope($key, ['issued_at' => '2026-11-25T11:00:00+00:00']);
$result = $fileLicence->load($unbound);
check(!$result->done && $result->detail === 'licensing_snapshot_not_bound', 'a file without the site address is refused');
$bound = $fx->envelope($key, ['issued_at' => '2026-11-25T11:00:00+00:00', 'site_hosts' => ['cms.example.com'], 'fresh_until' => '2027-05-25T11:00:00+00:00']);
check($fileLicence->load($bound)->reasonCode === 'licence_loaded' && $fileLicence->overview()['state'] === 'active', 'a bound file is loaded');

// --- A coupon: the shape of Larena Server, every refusal, the answer verified.
$couponSite = $fx->site($fx->folder() . '/snapshot.json');
$coupon = new SiteCoupon($couponSite, static fn () => $source($siteKey));
$server->reset();
$server->refreshed = $fx->envelope($key, ['issued_at' => '2026-11-25T11:00:00+00:00']);
check($coupon->redeem('x')->reasonCode === 'coupon_malformed' && $server->log() === [], 'a malformed coupon asks nothing');
check((new SiteCoupon($couponSite, static fn () => $source(null)))->redeem('LARENA-2026-ABCD')->reasonCode === 'site_key_required', 'no site key: nothing asked');
foreach (SiteCoupon::SERVER_REFUSALS as $refusal) {
    $server->reset();
    $server->answers = ['/coupon' => [409, json_encode(['error' => $refusal], JSON_THROW_ON_ERROR)]];
    $result = $coupon->redeem('larena 2026 abcd');
    // The registration server's answer lost behind the update server: the coupon may be spent, as with no answer at all.
    // The update server checks the signature after the coupon is spent.
    [$expected, $detail] = match ($refusal) {
        'registration_unavailable' => ['coupon_redeem_unanswered', ''],
        'license_signature_invalid' => ['coupon_answer_refused', 'license_signature_invalid'],
        default => [$refusal, ''],
    };
    check(!$result->done && $result->reasonCode === $expected && $result->detail === $detail && $result->requested, 'the server refusal comes back: ' . $refusal);
    check(count($server->log()) === 1, 'a named refusal asks no other source: ' . $refusal);
}
$server->reset();
$granted = json_decode($fx->envelope($key, ['capabilities' => [$docara], 'issued_at' => '2026-11-25T11:00:00+00:00',
    'updates_until' => ['larena/docara' => '2027-11-26T00:00:00+00:00']]), true, 8, JSON_THROW_ON_ERROR);
$granted['schema'] = 'larena.entitlement-envelope';
$granted['schema_version'] = 1;
$granted['coupon'] = ['mode' => 'granted', 'offer' => 'docara-addon', 'ends_at' => '2027-11-26T00:00:00+00:00'];
$server->answers = ['/coupon' => [200, json_encode($granted, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)]];
$result = $coupon->redeem('  larena 2026 abcd ');
check($result->done && $result->reasonCode === 'coupon_granted' && $result->offer === 'docara-addon' && $result->endsAt?->format('Y-m-d') === '2027-11-26', 'a coupon is redeemed');
$sent = json_decode((string) $server->log()[0]['body'], true, 4, JSON_THROW_ON_ERROR);
check($server->log()[0]['url'] === 'https://updates.example.com/r/larena/stable/coupon' && $sent === ['code' => 'larena 2026 abcd'], 'POST <source>/coupon {"code"}');
check($server->log()[0]['headers']['Authorization'] === 'Bearer ' . $siteKey, 'the coupon goes with the site key');
check($couponSite->allows($docara) && $couponSite->updatesUntil('larena/docara')?->format('Y-m-d') === '2027-11-26', 'the addon is in the kept snapshot');
check(!str_contains(json_encode($result->toArray(), JSON_THROW_ON_ERROR), 'abcd'), 'the coupon is not in the result');
$granted['coupon']['mode'] = 'renewed';
$renewed = json_decode($fx->envelope($key, ['capabilities' => [$docara], 'issued_at' => '2026-11-25T11:10:00+00:00']), true, 8, JSON_THROW_ON_ERROR);
$renewed['coupon'] = ['mode' => 'renewed', 'offer' => 'docara-addon', 'ends_at' => '2028-11-26T00:00:00+00:00'];
$server->answers = ['/coupon' => [200, json_encode($renewed, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)]];
check($coupon->redeem('LARENA-2026-EFGH')->reasonCode === 'coupon_renewed', 'a renewal says so');
$server->refreshed = json_encode($renewed, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
$server->answers = ['/coupon' => [200, $forger->envelope($key, ['issued_at' => '2026-11-25T11:20:00+00:00'])]];
$result = $coupon->redeem('LARENA-2026-IJKL');
check(!$result->done && $result->reasonCode === 'coupon_answer_refused' && $result->detail === 'licensing_signature_invalid', 'a forged coupon answer is refused');
$server->answers = ['/coupon' => [500, 'oops']];
check($coupon->redeem('LARENA-2026-MNOP')->reasonCode === 'coupon_redeem_unanswered', 'an unnamed answer: the coupon may be spent');

// --- A refusal this site does not know: said to be one, with its code; a broken server, a page or a proxy is not one.
$sources = ['https://updates.example.com/r/larena/stable', 'https://updates.example.org/r/larena/stable'];
$twoServers = new SiteCoupon($couponSite, static fn () => $source($siteKey, $sources));
$answers = [
    // status, body, reason, detail
    [409, '{"error":"coupon_region_closed"}', 'coupon_refused_code', 'coupon_region_closed'],
    [422, '{"error":"coupon_region_closed"}', 'coupon_refused_code', 'coupon_region_closed'],
    [400, '{"error":"coupon_region_closed"}', 'coupon_refused_code', 'coupon_region_closed'],
    [409, '{"error":"' . str_repeat('a', 64) . '"}', 'coupon_refused_code', str_repeat('a', 64)],
    // Not a code: the refusal without it.
    [409, '{"error":"<b>Bad</b> LARENA-2026"}', 'coupon_refused', ''],
    [409, '{"error":"купон"}', 'coupon_refused', ''],
    [409, '{"error":"' . str_repeat('a', 65) . '"}', 'coupon_refused', ''],
    [409, '{"error":"coupon_region_closed\\n"}', 'coupon_refused', ''],
    // Not surely the server's refusal: as a lost connection, nothing said of a refusal (redeemed: maybe spent).
    [500, '{"error":"coupon_region_closed"}', 'coupon_request_failed', ''],
    [503, '{"error":"coupon_region_closed"}', 'coupon_request_failed', ''],
    [302, '{"error":"coupon_region_closed"}', 'coupon_request_failed', ''],
    [400, '{"error":"Connection to the cache was lost"}', 'coupon_request_failed', ''],
    [409, '<html><body>Conflict</body></html>', 'coupon_request_failed', ''],
    [403, '{"error":"forbidden","request_id":"1"}', 'coupon_request_failed', ''],
    [422, '{"message":"Invalid","errors":{"code":["x"]}}', 'coupon_request_failed', ''],
    [409, '{"error":{"code":"coupon_region_closed"}}', 'coupon_request_failed', ''],
    [409, '{"error":""}', 'coupon_request_failed', ''],
    [409, '"coupon_region_closed"', 'coupon_request_failed', ''],
    [409, '', 'coupon_request_failed', ''],
    [409, '{"error":"' . str_repeat('a', 5000) . '"}', 'coupon_request_failed', ''],
];
foreach ($answers as [$status, $body, $reason, $detail]) {
    $what = $status . ' ' . substr($body, 0, 60);
    $server->reset();
    $server->answers = ['/coupon' => [$status, $body]];
    $result = $twoServers->redeem('LARENA-2026-ABCD', 'cc_0123456789abcdef0123');
    // Redeemed, a code this site does not know does not say that the coupon is unspent; the check spends nothing.
    $redeemed = ['coupon_request_failed' => 'coupon_redeem_unanswered', 'coupon_refused' => 'coupon_redeem_refused', 'coupon_refused_code' => 'coupon_redeem_refused_code'][$reason];
    check(!$result->done && $result->requested && $result->reasonCode === $redeemed && $result->detail === $detail, 'redeem: ' . $what . ', got ' . $result->reasonCode . ' ' . $result->detail);
    check(count($server->log()) === ($reason === 'coupon_request_failed' ? 2 : 1), 'a refusal asks no other server, anything else does: ' . $what);
    $server->answers = ['/coupon/check' => [$status, $body]];
    $refused = $twoServers->check('LARENA-2026-ABCD');
    check(!$refused->done && $refused->reasonCode === $reason && $refused->detail === $detail && $refused->toArray()['detail'] === $detail, 'check: ' . $what . ', got ' . $refused->reasonCode);
}
$server->answers = ['/coupon' => [404, '{"error":"coupon_region_closed"}']];
check($coupon->redeem('LARENA-2026-ABCD')->reasonCode === 'coupon_request_failed', 'an address the server lacks is not a refusal');
$server->down = true;
check($coupon->redeem('LARENA-2026-ABCD')->reasonCode === 'coupon_redeem_unanswered' && $twoServers->redeem('LARENA-2026-ABCD')->reasonCode === 'coupon_redeem_unanswered',
    'a connection lost while redeeming, one server or two: maybe spent');
check($coupon->check('LARENA-2026-ABCD')->reasonCode === 'coupon_request_failed', 'a connection lost while checking: not spent');
$server->down = false;
// Two servers: the first may have taken the coupon and did not say, so no refusal of the second (it is «used» by our own
// first request, too) says the coupon is unspent or by whom it was used; its licence does. A 404 took nothing.
$pair = static fn (?array $first, ?array $second): SiteCoupon => new SiteCoupon($couponSite, static fn () => new SnapshotSource($sources, $siteKey,
    static fn (string $url): array => str_ends_with($url, '/entitlement') ? [200, $server->refreshed] : (str_contains($url, 'example.com') ? $first : $second) ?? throw new RuntimeException('lost')));
$refusedBy = static fn (string $code): array => [409, json_encode(['error' => $code], JSON_THROW_ON_ERROR)];
$absent = [404, 'Not found'];
foreach (['lost' => null, '500' => [500, 'oops'], '503' => [503, '']] as $how => $first) {
    foreach (['coupon_region_closed', ...SiteCoupon::SERVER_REFUSALS] as $code) {
        check($pair($first, $refusedBy($code))->redeem('LARENA-2026-ABCD')->reasonCode === 'coupon_redeem_unanswered', "{$how}, then {$code}: maybe spent");
    }
    foreach (['lost' => null, '502' => [502, ''], '404' => $absent] as $then => $second) {
        check($pair($first, $second)->redeem('LARENA-2026-ABCD')->reasonCode === 'coupon_redeem_unanswered', "{$how}, then {$then}: maybe spent");
    }
    check($pair($first, [200, json_encode($renewed, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)])->redeem('LARENA-2026-ABCD')->reasonCode === 'coupon_renewed', "{$how}, then the licence: it counts");
    check($pair($first, $refusedBy('coupon_unknown'))->check('LARENA-2026-ABCD')->reasonCode === 'coupon_unknown', "{$how}: a check spends nothing, the second server's refusal counts");
}
check($pair($absent, $refusedBy('coupon_region_closed'))->redeem('LARENA-2026-ABCD')->reasonCode === 'coupon_redeem_refused_code', 'the first lacks the address: the second refusal counts');
check($pair($absent, $absent)->redeem('LARENA-2026-ABCD')->reasonCode === 'coupon_request_failed', 'both lack the address: nothing spent');
check($pair($absent, null)->redeem('LARENA-2026-ABCD')->reasonCode === 'coupon_redeem_unanswered', 'lost at the second: maybe spent');
// The registration server away behind the update server: redeemed, the coupon may be spent, whichever server says it; the
// check spends nothing and says «try again later».
$away = [503, '{"error":"registration_unavailable"}'];
foreach (['nothing' => null, '500' => [500, 'oops'], '404' => $absent, 'a refusal' => $refusedBy('coupon_unknown'), 'the same' => $away] as $how => $other) {
    check($pair($away, $other)->redeem('LARENA-2026-ABCD')->reasonCode === 'coupon_redeem_unanswered', "the registration server is away, the other server says {$how}: maybe spent");
    check($pair($away, $other)->check('LARENA-2026-ABCD')->reasonCode === 'registration_unavailable', "the check, the other server says {$how}: the registration server is away");
}
// The update server got a licence it could not verify: the coupon is already spent. The check
// signs nothing: such an answer there is a failed request, nothing spent.
$unsigned = [503, '{"error":"license_signature_invalid"}'];
foreach (['nothing' => null, '500' => [500, 'oops'], '404' => $absent, 'a refusal' => $refusedBy('coupon_unknown'), 'the same' => $unsigned] as $how => $other) {
    check($pair($unsigned, $other)->redeem('LARENA-2026-ABCD')->reasonCode === 'coupon_answer_refused', "a signature refused, the other server says {$how}: support, maybe spent");
}
check($pair($absent, $unsigned)->redeem('LARENA-2026-ABCD')->reasonCode === 'coupon_answer_refused', 'the first lacks the address, the second refused the signature: support');
check($pair(null, $unsigned)->redeem('LARENA-2026-ABCD')->reasonCode === 'coupon_redeem_unanswered', 'lost, then a refused signature: maybe spent');
check($pair($unsigned, null)->check('LARENA-2026-ABCD')->reasonCode === 'coupon_request_failed' && $pair($unsigned, $unsigned)->check('LARENA-2026-ABCD')->reasonCode === 'coupon_request_failed',
    'the check and a refused signature: as before');
foreach (['lost' => null, '500' => [500, 'oops'], '404' => $absent] as $how => $first) {
    check($pair($first, $away)->redeem('LARENA-2026-ABCD')->reasonCode === 'coupon_redeem_unanswered', "{$how}, then the registration server is away: maybe spent");
    check($pair($first, $away)->check('LARENA-2026-ABCD')->reasonCode === 'registration_unavailable', "{$how}, then the registration server is away: said by the check");
}

// --- A coupon in two steps (owner 2026-11-30, N2): the check spends nothing and hands a confirmation for 10 minutes.
$now = new DateTimeImmutable('2026-11-30T12:00:00+00:00');
$checkAnswer = ['schema' => 'larena.coupon-check', 'mode' => 'granted', 'offer' => 'docara-addon', 'title' => 'Docara',
    'ends_at' => '2027-11-30T00:00:00+00:00', 'confirmation' => 'cc_0123456789abcdef0123', 'expires_at' => '2026-11-30T12:10:00+00:00'];
$server->reset();
$server->answers = ['/coupon/check' => [200, json_encode($checkAnswer, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)]];
$snapshotBefore = (string) @file_get_contents($fx->folder() . '/snapshot.json');
$preview = $coupon->check(' larena 2026 qrst ', $now);
check($preview->done && $preview->reasonCode === 'coupon_checked' && $preview->confirmed() && $preview->mode === 'granted' && $preview->offer === 'docara-addon'
    && $preview->title === 'Docara' && $preview->endsAt?->format('Y-m-d') === '2027-11-30' && $preview->expiresAt?->format('H:i') === '12:10', 'the check says what the coupon gives');
check(count($server->log()) === 1 && $server->log()[0]['url'] === 'https://updates.example.com/r/larena/stable/coupon/check'
    && json_decode((string) $server->log()[0]['body'], true) === ['code' => 'larena 2026 qrst'], 'POST <source>/coupon/check {"code"}');
check((string) @file_get_contents($fx->folder() . '/snapshot.json') === $snapshotBefore, 'the check keeps nothing');
check(!str_contains(json_encode($preview->toArray(), JSON_THROW_ON_ERROR), 'cc_0123') && !str_contains(json_encode($preview->toArray(), JSON_THROW_ON_ERROR), 'qrst'), 'neither token nor coupon in the result');
foreach (['mode' => 'swap', 'offer' => 'Bad Offer', 'confirmation' => 'short', 'expires_at' => '2026-11-30T11:59:00+00:00', 'ends_at' => 'tomorrow', 'schema' => 'other'] as $field => $bad) {
    $server->answers = ['/coupon/check' => [200, json_encode([$field => $bad] + $checkAnswer, JSON_THROW_ON_ERROR)]];
    check($coupon->check('LARENA-2026-QRST', $now)->reasonCode === 'coupon_check_invalid', 'a check answer out of shape: ' . $field);
}
$server->answers = ['/coupon/check' => [200, json_encode(['expires_at' => '2026-11-30T13:00:00+00:00'] + $checkAnswer, JSON_THROW_ON_ERROR)]];
check($coupon->check('LARENA-2026-QRST', $now)->reasonCode === 'coupon_check_invalid', 'a confirmation longer than 10 minutes is refused');
foreach (SiteCoupon::CHECK_REFUSALS as $refusal) {
    $server->answers = ['/coupon/check' => [409, json_encode(['error' => $refusal], JSON_THROW_ON_ERROR)]];
    $refused = $coupon->check('LARENA-2026-QRST', $now);
    check(!$refused->done && $refused->reasonCode === $refusal && $refused->requested, 'a check refusal comes back: ' . $refusal);
}
$server->answers = [];
$unsupported = $coupon->check('LARENA-2026-QRST', $now);
check($unsupported->done && $unsupported->reasonCode === 'coupon_check_unsupported' && !$unsupported->confirmed(), 'a server without the check: spent at once, said so');
$server->answers = ['/coupon/check' => [500, 'oops']];
check($coupon->check('LARENA-2026-QRST', $now)->reasonCode === 'coupon_request_failed', 'a failed check spends nothing');
check($coupon->redeem('LARENA-2026-QRST', 'bad token!')->reasonCode === 'coupon_confirmation_invalid', 'a token out of shape asks nothing');
$server->reset();
$changed = json_decode($fx->envelope($key, ['capabilities' => [$docara], 'issued_at' => '2026-11-25T11:30:00+00:00']), true, 8, JSON_THROW_ON_ERROR);
$changed['coupon'] = ['mode' => 'changed', 'offer' => 'docara-addon', 'ends_at' => '2027-11-30T00:00:00+00:00'];
$server->answers = ['/coupon' => [200, json_encode($changed, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)]];
check($coupon->redeem('LARENA-2026-QRST', 'cc_0123456789abcdef0123')->reasonCode === 'coupon_changed_offer', 'step 2: an offer change says so');
check(json_decode((string) $server->log()[0]['body'], true) === ['code' => 'LARENA-2026-QRST', 'confirmation' => 'cc_0123456789abcdef0123'], 'step 2 sends the confirmation');

// --- The addon list: from the catalog without a kept list, from the server once fetched; states decided by the snapshot.
$addonsSite = $fx->site($fx->folder() . '/snapshot.json');
$addonsPath = $fx->folder() . '/addons.json';
$installed = ['larena/chat' => true];
$addons = new SiteAddons($addonsSite, $catalog, static fn () => $source($siteKey), $addonsPath,
    static fn (string $package): bool => $installed[$package] ?? false, 'https://shop.example.com/larena');
$list = $addons->list();
check($list['source'] === 'catalog' && $list['addons'] !== [], 'without a kept list the catalog stands in');
$chatAddon = $addons->get('larena-chat');
check($chatAddon !== null && $chatAddon['state'] === SiteAddons::AVAILABLE && $chatAddon['installed'] && $chatAddon['trial_capability'] === $chat
    && $chatAddon['trial_days'] === 14 && $chatAddon['shop_url'] === 'https://shop.example.com/larena', 'an installed addon not held offers 14 days and the shop');
$server->answers = ['/addons' => [200, json_encode(['schema' => 'larena.addon-list', 'schema_version' => 1, 'product' => 'larena', 'addons' => [
    ['offer' => 'docara-addon', 'title' => 'Docara', 'capabilities' => [$docara], 'packages' => ['larena/docara'], 'state' => 'held', 'until' => null,
        'shop_url' => 'https://shop.example.com/docara'],
    ['offer' => 'chat-addon', 'title' => 'Чат', 'capabilities' => [$chat], 'packages' => ['larena/chat'], 'state' => 'available', 'until' => null, 'shop_url' => null],
    ['offer' => 'Bad Offer', 'capabilities' => [], 'packages' => []],
    ['offer' => 'evil', 'title' => 'x', 'capabilities' => [], 'packages' => [], 'shop_url' => 'javascript:alert(1)'],
]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]];
$server->reset();
check($addons->refresh()->reasonCode === 'addons_refreshed', 'the list is fetched');
check($server->log()[0]['url'] === 'https://updates.example.com/r/larena/stable/addons' && $server->log()[0]['body'] === null, 'GET <source>/addons');
$list = $addons->list();
check($list['source'] === 'server' && count($list['addons']) === 3, 'the server list is kept; a bad offer is dropped');
$docaraAddon = $addons->get('docara-addon');
check($docaraAddon['state'] === SiteAddons::AVAILABLE && !$docaraAddon['installed'], 'the server says held, the snapshot does not: available (the snapshot decides)');
check($addons->get('evil')['shop_url'] === 'https://shop.example.com/larena', 'a non-https shop address is dropped for the site one');
// After a coupon the snapshot holds Docara: held, with its «updates until».
$heldEnvelope = $fx->envelope($key, ['capabilities' => [$docara], 'issued_at' => '2026-11-25T11:00:00+00:00', 'updates_until' => ['larena/docara' => '2027-11-26T00:00:00+00:00']]);
$addonsSite->accept($heldEnvelope, 'refresh');
$docaraAddon = $addons->get('docara-addon');
check($docaraAddon['state'] === SiteAddons::HELD && $docaraAddon['until'] === '2027-11-26T00:00:00+00:00' && $docaraAddon['trial_capability'] === null, 'held with its updates date');
// A running trial: the trial end.
$trialEnvelope = $fx->envelope($key, ['status' => 'active', 'capabilities' => [$docara, $chat], 'issued_at' => '2026-11-25T11:30:00+00:00',
    'trials' => [$chat => '2026-12-09T11:30:00+00:00']]);
$addonsSite->accept($trialEnvelope, 'refresh');
check($addons->get('chat-addon')['state'] === SiteAddons::TRIAL && $addons->get('chat-addon')['until'] === '2026-12-09T11:30:00+00:00', 'a trial shows its end');
$server->answers = ['/addons' => [200, '{"schema":"other"}']];
check($addons->refresh()->reasonCode === 'addons_list_invalid' && $addons->list()['source'] === 'server', 'an unreadable list keeps the previous one');
$server->down = true;
check($addons->refresh()->reasonCode === 'addons_request_failed', 'a server down keeps the previous list');
$server->down = false;
// A test address: held, never a trial offer.
$devAddons = new SiteAddons($fx->site($fx->folder() . '/snapshot.json', 'larena.test'), $catalog, static fn () => $source($siteKey), $fx->folder() . '/addons.json',
    static fn (string $package): bool => false);
check($devAddons->get('larena-chat')['state'] === SiteAddons::HELD && $devAddons->get('larena-chat')['trial_capability'] === null, 'a test address holds every addon');

// --- Matrix 10b (variant C): updates until a past day — the addon keeps working, its updates have ended; a future
// date (or today) is unchanged. The licence says which packages ended, the admin bar one `info` per product or addon.
$endedSite = $fx->site($fx->folder() . '/snapshot.json', 'cms.example.com', '2026-11-28T12:00:00+00:00');
$endedSite->accept($fx->envelope($key, ['capabilities' => [$docara, $chat], 'issued_at' => '2026-11-28T10:00:00+00:00', 'valid_until' => '2026-12-28T10:00:00+00:00',
    'updates_until' => ['larena/docara' => '2026-11-27T00:00:00+00:00', 'larena/chat' => '2027-06-01T00:00:00+00:00', '*' => '2026-11-27T00:00:00+00:00',
        'larena/today' => '2026-11-28T00:00:00+00:00']]), 'refresh');
check($endedSite->updatesEnded(new DateTimeImmutable('2026-11-27T23:59:59+00:00')) && !$endedSite->updatesEnded(new DateTimeImmutable('2026-11-28T00:00:00+00:00')),
    'updates end the day after their date');
$endedPath = $fx->folder() . '/addons.json';
$endedAddons = new SiteAddons($endedSite, $catalog, static fn () => $source($siteKey), $endedPath, static fn (string $package): bool => true);
$server->answers = ['/addons' => [200, json_encode(['schema' => 'larena.addon-list', 'schema_version' => 1, 'product' => 'larena', 'addons' => [
    ['offer' => 'docara-addon', 'title' => 'Docara', 'capabilities' => [$docara], 'packages' => ['larena/docara'], 'shop_url' => 'https://shop.example.com/docara'],
    ['offer' => 'chat-addon', 'title' => 'Чат', 'capabilities' => [$chat], 'packages' => ['larena/chat'], 'shop_url' => null],
]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]];
check($endedAddons->refresh()->done, 'the list for ended updates');
$ended = $endedAddons->get('docara-addon');
check($ended['state'] === SiteAddons::HELD && $ended['updates_ended'] === true && $ended['until'] === '2026-11-27T00:00:00+00:00', 'a past updates date: held, updates ended');
check($endedAddons->get('chat-addon')['updates_ended'] === false, 'a future updates date: nothing ended');
check($endedAddons->shopFor('larena/docara') === 'https://shop.example.com/docara' && $endedAddons->shopFor('larena/chat') === null && $endedAddons->shopFor('*') === null,
    '«Продлить» goes to the addon shop; none known: null (the coupon form)');
check((new SiteAddons($endedSite, $catalog, static fn () => $source($siteKey), $endedPath, static fn (string $package): bool => true, 'https://shop.example.com/larena'))
    ->shopFor('*') === 'https://shop.example.com/larena', 'the product renews in the site shop');
$endedOverview = (new SiteLicence($endedSite, new SiteKeyStore($fx->folder() . '/site-key'), static fn (?string $given) => $source($given), null))->overview();
check($endedOverview['updates_ended'] === ['larena/docara', '*'], 'the licence names the ended packages, not today\'s or a future one: ' . json_encode($endedOverview['updates_ended']));
$signals = LicensingAdminSignal::forUpdates($endedSite, $endedAddons->list()['addons']);
check(count($signals) === 2 && $signals[0]->id === 'licensing:updates-ended:product' && $signals[0]->level === 'info' && $signals[0]->textKey === 'updates_ended'
    && $signals[0]->replace['date'] === '27.11.2026' && $signals[0]->route === LicensingAdminSignal::ADDONS_ROUTE, 'the product: one info alert, stable id');
check($signals[1]->id === 'licensing:updates-ended:' . $docara && $signals[1]->replace === ['name' => 'Docara', 'date' => '27.11.2026'] && $signals[1]->level === 'info' && $signals[1]->textKey === 'updates_ended_addon'
    && str_contains((require __DIR__ . '/../../resources/lang/ru/licensing.php')['alerts']['updates_ended_addon'] ?? '', 'дополнения «:name»'),
    'the addon: one info alert per addon, id by its capability');
check(LicensingAdminSignal::forUpdates($endedSite, $endedAddons->list()["addons"]) == $signals, 'the same ids each time');
$futureSite = $fx->site($fx->folder() . '/snapshot.json', 'cms.example.com', '2026-11-28T12:00:00+00:00');
$futureSite->accept($fx->envelope($key, ['capabilities' => [$docara], 'issued_at' => '2026-11-28T10:00:00+00:00', 'valid_until' => '2026-12-28T10:00:00+00:00',
    'updates_until' => ['larena/docara' => '2027-11-27T00:00:00+00:00', '*' => '2027-11-27T00:00:00+00:00']]), 'refresh');
$futureAddons = new SiteAddons($futureSite, $catalog, static fn () => $source($siteKey), $endedPath, static fn (string $package): bool => true);
check($futureAddons->get('docara-addon')['updates_ended'] === false && LicensingAdminSignal::forUpdates($futureSite, $futureAddons->list()['addons']) === [], 'future dates: no mark, no alert');
$devEnded = $fx->site($fx->folder() . '/snapshot.json', 'larena.test', '2026-11-28T12:00:00+00:00');
check(LicensingAdminSignal::forUpdates($devEnded, []) === [], 'a test address: nothing ended');

// --- §5.2/§5.3: a suspended or revoked licence closes every paid addon with its reason (not «Можно подключить», no trial);
// an expired one keeps what it holds. The overview gives the state and licence_until for every status.
foreach (['active' => [SiteAddons::HELD, null], 'trial' => [SiteAddons::TRIAL, null], 'grace' => [SiteAddons::HELD, null], 'expired' => [SiteAddons::HELD, null],
    'suspended' => [SiteAddons::CLOSED, 'licence_suspended'], 'revoked' => [SiteAddons::CLOSED, 'licence_revoked']] as $licence => [$addonState, $closedReason]) {
    $statusSite = $fx->site($fx->folder() . '/snapshot.json', 'cms.example.com', '2026-11-28T12:00:00+00:00');
    $statusSite->accept($fx->envelope($key, ['status' => $licence, 'capabilities' => [$docara], 'issued_at' => '2026-11-28T10:00:00+00:00', 'valid_until' => '2026-12-28T10:00:00+00:00',
        'licence_until' => '2027-11-26T00:00:00+00:00', 'updates_until' => ['*' => '2026-11-27T00:00:00+00:00']]), 'refresh');
    $statusAddons = new SiteAddons($statusSite, $catalog, static fn () => $source($siteKey), $endedPath, static fn (string $package): bool => true, 'https://shop.example.com/larena');
    $docaraState = $statusAddons->get('docara-addon');
    $chatState = $statusAddons->get('chat-addon');
    check($docaraState['state'] === $addonState && $docaraState['closed_reason'] === $closedReason, "{$licence}: a held addon is {$addonState}, got {$docaraState['state']}");
    check($closedReason === null ? $chatState['state'] === SiteAddons::AVAILABLE : ($chatState['state'] === SiteAddons::CLOSED && $chatState['closed_reason'] === $closedReason
        && $chatState['trial_capability'] === null), "{$licence}: an addon not held is " . ($closedReason === null ? 'available' : 'closed, no trial'));
    $statusOverview = (new SiteLicence($statusSite, new SiteKeyStore($fx->folder() . '/site-key'), static fn (?string $given) => $source($given), null))->overview();
    $expected = in_array($licence, ['suspended', 'revoked', 'expired'], true) ? $licence : 'active';
    check($statusOverview['state'] === $expected && $statusOverview['licence_status'] === $licence && $statusOverview['licence_until'] === '2027-11-26T00:00:00+00:00',
        "{$licence}: the overview says {$expected} and licence_until, got " . json_encode([$statusOverview['state'], $statusOverview['licence_until']]));
    $productEnded = array_filter(LicensingAdminSignal::forUpdates($statusSite, []), static fn ($signal): bool => $signal->id === 'licensing:updates-ended:product');
    check(($productEnded !== []) === ($expected === 'active'), "{$licence}: the product's «updates ended» only while the licence runs (its own alert says the rest)");
}

// --- Words for every reason, in both languages; the source never prints the key.
foreach (['ru', 'en'] as $locale) {
    $words = require $root . '/resources/lang/' . $locale . '/licensing.php';
    foreach ([...SiteLicence::REASONS, ...SiteCoupon::REASONS, 'addons_refreshed', 'addons_request_failed', 'addons_list_invalid'] as $reason) {
        check(is_string($words['licence']['reasons'][$reason] ?? null) && $words['licence']['reasons'][$reason] !== '', $locale . ' words for ' . $reason);
    }
    foreach (['license_offer_differs', 'license_term_exceeds_offer', 'coupon_offer_retired', 'coupon_refused', 'coupon_refused_code', 'coupon_not_sent'] as $reason) {
        check(str_contains($words['licence']['reasons'][$reason], $locale === 'ru' ? 'не потрачен' : 'not spent'), $locale . ': the coupon is not spent, said for ' . $reason);
    }
    // After a redemption without a clear answer nothing promises that the coupon is unspent.
    // Nor do the refusals the registration server gives before it looks whether the coupon was spent (by an earlier try).
    foreach ([...SiteCoupon::MAYBE_SPENT, 'registration_unavailable', 'coupon_unknown', 'coupon_already_redeemed',
        'coupon_confirmation_invalid', 'coupon_confirmation_expired', 'coupon_confirmation_required', 'coupon_changed'] as $reason) {
        check(!str_contains($words['licence']['reasons'][$reason], $locale === 'ru' ? 'не потрачен' : 'not spent'), $locale . ': no promise in ' . $reason);
    }
    foreach (SiteCoupon::MAYBE_SPENT as $reason) {
        check(str_contains($words['licence']['reasons'][$reason], $locale === 'ru' ? 'Купон мог быть применён, повторно его не вводите. На странице «Лицензия» нажмите «Обновить сейчас»'
            : 'The coupon may have been applied, do not enter it again. On the “Licence” page press “Refresh now”'), $locale . ': what to do about it, said for ' . $reason);
    }
    check(str_contains($words['licence']['reasons']['coupon_refused_code'], ':detail') && !str_contains($words['licence']['reasons']['coupon_refused'], ':'), $locale . ': the code only where there is one');
    foreach (['active', 'trial', 'grace', 'stale', 'expired', 'suspended', 'revoked', 'missing', 'invalid', 'development'] as $state) {
        check(is_string($words['licence']['states'][$state] ?? null) && $words['licence']['states'][$state] !== '', $locale . ' words for state ' . $state);
    }
    foreach (SiteAddons::CLOSING_REASONS as $reason) {
        check(is_string($words['licence']['closed'][$reason] ?? null) && $words['licence']['closed'][$reason] !== '', $locale . ' words for a closed addon: ' . $reason);
    }
    check(str_contains($words['licence']['closed']['licence_suspended'], $locale === 'ru' ? 'приостановлена' : 'suspended'), $locale . ': «Закрыто: лицензия приостановлена»');
}
check(!str_contains(print_r($source($siteKey), true), $siteKey), 'the source never prints the key');

echo "SiteLicenceSectionTest passed\n";
