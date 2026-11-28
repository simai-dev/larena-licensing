<?php

declare(strict_types=1);

use Larena\Licensing\Laravel\Console\LicensingDeveloperKeyCommand;
use Larena\Licensing\Site\AnyDevelopmentAccess;
use Larena\Licensing\Site\DeveloperAccessRefused;
use Larena\Licensing\Site\DeveloperAccessState;
use Larena\Licensing\Site\DeveloperKeyAccess;
use Larena\Licensing\Site\DeveloperKeyStore;
use Larena\Licensing\Site\FileSnapshotStore;
use Larena\Licensing\Site\LicensingState;
use Larena\Licensing\Site\SiteDeveloperKey;
use Larena\Licensing\Site\SiteLicensing;
use Larena\Licensing\Site\SnapshotSource;
use Larena\Licensing\Site\SnapshotVerifier;
use Larena\Licensing\Site\TestAddresses;
use Larena\Licensing\Site\TrustedKeys;

require_once __DIR__ . '/../support/site-licensing-fixtures.php';

// The partner developer key (Specs §5.6, Larena Server contract S5 of 2026-11-28): a signed larena.developer-access
// makes the site a development copy; a wrong signer, another product, an expired or revoked access does not; the key
// never shows. Throwaway sodium keys made here; nothing real is called.

/** Signs a larena.developer-access with throwaway keys, the way the registration server does. */
final class DeveloperAccessFixture
{
    /** @var array<string,string> */
    private array $secrets = [];

    /** @var array<string,string> */
    public array $public = [];

    public function key(string $id): void
    {
        $pair = sodium_crypto_sign_keypair();
        $this->secrets[$id] = sodium_crypto_sign_secretkey($pair);
        $this->public[$id] = base64_encode(sodium_crypto_sign_publickey($pair));
    }

    /** @param array<string,mixed> $fields */
    public function answer(string $keyId, array $fields = [], bool $signatureAsObject = false): string
    {
        $bytes = json_encode(array_merge([
            'schema' => 'larena.developer-access',
            'schema_version' => 1,
            'developer_id' => 'dev_0123456789abcdef',
            'client' => 'client_partner',
            'product' => 'larena',
            'packages' => ['larena/telephony', 'partner/crm'],
            'state' => 'active',
            'issued_at' => '2026-11-25T10:00:00+00:00',
            'valid_until' => '2026-12-25T10:00:00+00:00',
        ], $fields), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $signature = ['key_id' => $keyId, 'signature' => base64_encode(sodium_crypto_sign_detached($bytes, $this->secrets[$keyId]))];

        return json_encode(['access' => $bytes, 'signature' => $signatureAsObject ? $signature : json_encode($signature, JSON_THROW_ON_ERROR)],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }
}

$fx = new SiteLicensingFixture();
$folder = $fx->folder();
$dev = new DeveloperAccessFixture();
$dev->key('larena-entitlement-test');
$forger = new DeveloperAccessFixture();
$forger->key('larena-entitlement-test');
$stranger = new DeveloperAccessFixture();
$stranger->key('larena-other-signer');
$developerKey = 'ldk_' . substr(strtr(base64_encode(random_bytes(48)), '+/', '-_'), 0, 48);
check(DeveloperKeyStore::valid($developerKey), 'the test key has the server format');

$now = '2026-11-26T12:00:00+00:00';
$clock = static function () use (&$now): DateTimeImmutable {
    return new DateTimeImmutable($now);
};
$trusted = TrustedKeys::from([$dev->public]);
$store = new DeveloperKeyStore($folder . '/developer-key');
$access = new DeveloperKeyAccess($trusted, 'larena', $store, $folder . '/developer-access.json', $clock);
$licensing = new SiteLicensing(
    new SnapshotVerifier($trusted, 'larena'),
    new FileSnapshotStore($folder . '/snapshot.json'),
    new AnyDevelopmentAccess($access, new TestAddresses()),
    'partner.example.com',
    [],
    $clock,
);

/** A fake update server for `/developer`: records each request and answers what it is told. */
$server = new class {
    /** @var list<array{url:string, headers:array<string,string>, body:?string}> */
    public array $requests = [];

    /** @var array{0:int,1:string} */
    public array $answer = [500, ''];

    public bool $down = false;
};
$source = new SnapshotSource(['https://update.example.com/r/larena/test'], null,
    static function (string $url, array $headers, int $timeout, int $connect, int $limit, ?string $body = null) use ($server): array {
        $server->requests[] = ['url' => $url, 'headers' => $headers, 'body' => $body];
        if ($server->down) {
            throw new RuntimeException('connection refused');
        }

        return $server->answer;
    });
$card = new SiteDeveloperKey($access, $store, static fn (): SnapshotSource => $source, $licensing);
$said = [];
$say = static function (mixed $value) use (&$said): void {
    $said[] = is_string($value) ? $value : print_r($value, true) . json_encode($value);
};

// No key: no development, the site is what its licence says.
check($access->status()->state === DeveloperAccessState::None, 'no key: state none');
check($licensing->status()->state === LicensingState::Missing, 'no key on a real address: no development');
check(!$licensing->allows('telephony.ai_voice'), 'no key: a paid capability stays closed');

// A malformed key is not kept and nothing is asked.
$result = $card->enter('ldk_short');
check(!$result->done && $result->reasonCode === 'developer_key_invalid' && !$store->has() && $server->requests === [], 'a malformed key is refused before anything is asked');

// A valid access: kept, verified, the site becomes a development copy with reason developer_key.
$server->answer = [200, $dev->answer('larena-entitlement-test')];
$result = $card->enter('  ' . $developerKey . "\n");
$say($result->toArray());
check($result->done && $result->reasonCode === 'developer_key_saved', 'a valid key and access: saved');
check(count($server->requests) === 1, 'one request');
$request = $server->requests[0];
check($request['url'] === 'https://update.example.com/r/larena/test/developer', 'POST <source>/developer');
check($request['body'] === '' && ($request['headers']['Authorization'] ?? null) === 'Bearer ' . $developerKey, 'the key only as Bearer, no body');
check(!str_contains($request['url'], $developerKey), 'the key is never in the address');
check(substr(sprintf('%o', fileperms($folder . '/developer-key')), -3) === '600', 'the key file is 0600');
check($access->status()->state === DeveloperAccessState::Active && $access->reason('partner.example.com') === DeveloperKeyAccess::REASON, 'active access: developer_key');
$status = $licensing->status();
check($status->state === LicensingState::Development && $status->reasonCode === 'developer_key', 'the site is a development copy by key');
check($licensing->allows('telephony.ai_voice'), 'a development copy has every capability');
check($licensing->allowsUpdate('larena/telephony', new DateTimeImmutable('2027-06-01T00:00:00+00:00'))->allowed, 'and every update');
$overview = $card->overview();
$say($overview);
check($overview['key_set'] && $overview['state'] === 'active' && $overview['developer_id'] === 'dev_0123456789abcdef'
    && $overview['packages'] === ['larena/telephony', 'partner/crm'] && $overview['valid_until'] === '2026-12-25T10:00:00+00:00', 'the card shows developer, packages and valid until');
check($access->keyFor('larena/telephony') === $developerKey && $access->keyFor('partner/crm') === $developerKey, 'the key goes for listed packages');
check($access->keyFor('larena/other') === null, 'never for a package the access does not list');
$line = LicensingDeveloperKeyCommand::summary($result, $overview);
$say($line);
check(str_contains($line, 'developer_id=dev_0123456789abcdef') && str_contains($line, 'packages=larena/telephony,partner/crm')
    && str_contains($line, 'valid_until=2026-12-25T10:00:00+00:00'), 'the command line names developer, packages and valid until');
$say($access);
$say($store);
$say($source);
$say(file_get_contents($folder . '/developer-access.json'));

// The signature as an object is the same answer.
$server->answer = [200, $dev->answer('larena-entitlement-test', ['issued_at' => '2026-11-26T10:00:00+00:00'], true)];
check($card->refresh()->done && $access->status()->active(), 'a signature object verifies too');

// `*` lists every closed package.
$server->answer = [200, $dev->answer('larena-entitlement-test', ['packages' => ['*']])];
check($card->refresh()->done && $access->keyFor('vendor/anything') === $developerKey, '`*` covers every package');

// A wrong signer: the same key id with another key, or an id the site does not trust → not taken, the kept one stays.
foreach ([[$forger, 'larena-entitlement-test', 'developer_access_signature_invalid'], [$stranger, 'larena-other-signer', 'developer_access_key_unknown']] as [$signer, $id, $code]) {
    $server->answer = [200, $signer->answer($id)];
    $result = $card->refresh();
    check(!$result->done && $result->reasonCode === 'developer_access_refused' && $result->detail === $code, 'a wrong signer is refused: ' . $code);
    check($access->status()->active(), 'the kept access stays after a refused answer');
}
$verifyRefusal = static function (string $answer) use ($access, $clock): ?string {
    try {
        $access->verify(DeveloperKeyAccess::envelope($answer), $clock());
    } catch (DeveloperAccessRefused $refused) {
        return $refused->reason();
    }

    return null;
};
check($verifyRefusal($dev->answer('larena-entitlement-test', ['product' => 'larena-panel'])) === 'developer_access_other_product', 'another product is refused');
check($verifyRefusal($dev->answer('larena-entitlement-test', ['schema' => 'larena.entitlement'])) === 'developer_access_unsupported', 'another schema is refused');
check($verifyRefusal($dev->answer('larena-entitlement-test', ['packages' => []])) === 'developer_access_malformed', 'no packages is refused');
check($verifyRefusal($dev->answer('larena-entitlement-test', ['developer_id' => 'someone'])) === 'developer_access_malformed', 'a malformed developer id is refused');
check($verifyRefusal($dev->answer('larena-entitlement-test', ['issued_at' => '2026-12-01T10:00:00+00:00'])) === 'developer_access_from_future', 'an access from the future is refused');
$revokedSigner = new DeveloperKeyAccess(TrustedKeys::from([$dev->public], [['larena-entitlement-test']]), 'larena', $store, $folder . '/other.json', $clock);
try {
    $revokedSigner->verify(DeveloperKeyAccess::envelope($dev->answer('larena-entitlement-test')));
    check(false, 'a revoked signing key must be refused');
} catch (DeveloperAccessRefused $refused) {
    check($refused->reason() === 'developer_access_key_revoked', 'a revoked signing key is refused');
}
// A kept access whose signer is no longer trusted does not give development.
$otherProduct = new DeveloperKeyAccess($trusted, 'larena-panel', $store, $folder . '/developer-access.json', $clock);
check($otherProduct->status()->state === DeveloperAccessState::Invalid && $otherProduct->status()->reasonCode === 'developer_access_other_product'
    && $otherProduct->reason('partner.example.com') === null, 'a kept access of another product gives no development');
$untrusted = new DeveloperKeyAccess(TrustedKeys::from([$stranger->public]), 'larena', $store, $folder . '/developer-access.json', $clock);
check($untrusted->status()->state === DeveloperAccessState::Invalid && $untrusted->reason('partner.example.com') === null, 'a kept access by an untrusted signer gives no development');

// Expired: past valid_until → no development; setting the clock back after it was seen gains nothing.
$server->answer = [200, $dev->answer('larena-entitlement-test', ['issued_at' => '2026-11-26T10:00:00+00:00', 'valid_until' => '2026-11-27T10:00:00+00:00'])];
check($card->refresh()->done, 'a one-day access is taken');
$now = '2026-11-28T12:00:00+00:00';
$licensing->reread();
check($access->status()->state === DeveloperAccessState::Expired && $access->status()->reasonCode === 'developer_access_expired', 'past valid_until: expired');
check($licensing->status()->state === LicensingState::Missing && !$licensing->allows('telephony.ai_voice'), 'an expired access gives no development');
check($access->keyFor('larena/telephony') === null, 'no key for downloads once expired');
$server->down = true;
check(!$card->refresh()->done, 'the server is down');
$server->down = false;
$now = '2026-11-26T12:00:00+00:00';
check($access->status()->state === DeveloperAccessState::Expired, 'the clock set back does not revive an expired access');

// A state other than active in the signed access: revoked → revoked; anything else → expired.
$now = '2026-11-28T13:00:00+00:00';
$server->answer = [200, $dev->answer('larena-entitlement-test', ['issued_at' => '2026-11-28T12:30:00+00:00', 'state' => 'revoked'])];
check($card->refresh()->done && $access->status()->state === DeveloperAccessState::Revoked, 'a signed revoked access: revoked');
$licensing->reread();
check($licensing->status()->state !== LicensingState::Development, 'a revoked access gives no development');
$server->answer = [200, $dev->answer('larena-entitlement-test', ['issued_at' => '2026-11-28T12:40:00+00:00', 'state' => 'suspended'])];
check($card->refresh()->done && $access->status()->state === DeveloperAccessState::Expired, 'another state is not active');

// The server's refusals about the key end the development copy at once; a server trouble keeps the access.
$server->answer = [200, $dev->answer('larena-entitlement-test', ['issued_at' => '2026-11-28T12:50:00+00:00'])];
check($card->refresh()->done && $access->status()->active(), 'active again');
$server->answer = [503, '{"error":"registration_unavailable"}'];
$result = $card->refresh();
check(!$result->done && $result->reasonCode === 'registration_unavailable' && $access->status()->active(), 'a server trouble keeps the kept access');
$server->answer = [500, 'oops'];
check($card->refresh()->reasonCode === 'developer_request_failed' && $access->status()->active(), 'an unnamed failure keeps the kept access');
foreach (['developer_key_revoked' => DeveloperAccessState::Revoked, 'developer_key_expired' => DeveloperAccessState::Expired, 'developer_key_unknown' => DeveloperAccessState::Unknown] as $code => $state) {
    $server->answer = [200, $dev->answer('larena-entitlement-test', ['issued_at' => '2026-11-28T12:55:00+00:00'])];
    check($card->refresh()->done && $access->status()->active(), 'active before ' . $code);
    $server->answer = [$code === 'developer_key_unknown' ? 404 : 403, '{"error":"' . $code . '"}'];
    $result = $card->refresh();
    $say($result->toArray());
    check(!$result->done && $result->reasonCode === $code, 'the server refusal is the reason: ' . $code);
    check($access->status()->state === $state && $access->keyFor('larena/telephony') === null, 'the access is dropped: ' . $code);
    check($licensing->status()->state !== LicensingState::Development, 'no development after ' . $code);
}

// A test address is still a development copy without any key (either way gives development).
$testSite = new SiteLicensing(new SnapshotVerifier($trusted, 'larena'), new FileSnapshotStore($folder . '/snapshot.json'),
    new AnyDevelopmentAccess(new DeveloperKeyAccess($trusted, 'larena', new DeveloperKeyStore($folder . '/none-key'), $folder . '/none.json', $clock), new TestAddresses()),
    'cms.test', [], $clock);
check($testSite->status()->reasonCode === TestAddresses::REASON, 'a test address without a key: development_address');

// «Забыть ключ»: the key and its access are gone.
$server->answer = [200, $dev->answer('larena-entitlement-test', ['issued_at' => '2026-11-28T12:58:00+00:00'])];
check($card->refresh()->done && $access->status()->active(), 'active before forgetting');
$result = $card->forget();
check($result->done && $result->reasonCode === 'developer_key_forgotten', 'forgotten');
check(!$store->has() && !is_file($folder . '/developer-access.json') && $access->status()->state === DeveloperAccessState::None, 'no key and no access are left');
check($licensing->status()->state !== LicensingState::Development, 'no development after forgetting');
check($card->refresh()->reasonCode === 'developer_key_missing', 'nothing to refresh without a key');

// The words of every reason exist in ru and en, and no output, file or words carry the key.
$root = dirname(__DIR__, 2);
foreach (['ru', 'en'] as $lang) {
    $words = require $root . '/resources/lang/' . $lang . '/licensing.php';
    foreach (SiteDeveloperKey::REASONS as $code) {
        check(is_string($words['licence']['reasons'][$code] ?? null), $lang . ' words for ' . $code);
    }
    foreach (['developer_access_malformed', 'developer_access_unsupported', 'developer_access_signature_malformed', 'developer_access_key_revoked',
        'developer_access_key_unknown', 'developer_access_signature_invalid', 'developer_access_other_product', 'developer_access_from_future'] as $detail) {
        check(is_string($words['licence']['details'][$detail] ?? null), $lang . ' words for the detail ' . $detail);
    }
    foreach (DeveloperAccessState::cases() as $state) {
        check(is_string($words['licence']['developer']['states'][$state->value] ?? null), $lang . ' words for the state ' . $state->value);
    }
}
foreach ($said as $text) {
    check(!str_contains($text, $developerKey) && !str_contains($text, substr($developerKey, 4)), 'the key never appears in output');
}

echo "DeveloperKeyAccessTest passed\n";
