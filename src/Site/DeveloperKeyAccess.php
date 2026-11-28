<?php

declare(strict_types=1);

namespace Larena\Licensing\Site;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use JsonException;

/**
 * A partner developer key makes the site a development copy (Specs §5.6, Larena Server contract S5 of 2026-11-28).
 *
 * The update server answers `POST <source>/developer` (the key as `Authorization: Bearer ldk_…`) with
 * `{"access": "<exact bytes>", "signature": "{\"key_id\":…,\"signature\":…}"}`: the registration server's
 * `larena.developer-access` schema_version 1 — `developer_id`, `client`, `product`, `packages` (vendor/name or `*`),
 * `state`, `issued_at`, `valid_until` — signed Ed25519 over the exact bytes by an entitlement key the site already
 * trusts for its snapshot ({@see TrustedKeys}; a revoked id wins). The site keeps it next to the snapshot
 * (`storage/app/larena/licensing/developer-access.json`); the key itself is kept by {@see DeveloperKeyStore}.
 *
 * {@see reason()} is `developer_key` while the kept access verifies, names this product, says `active` and is before its
 * `valid_until` — in the site's «now», which never goes back past the latest time seen or the access's issue. Anything
 * else is no development, with a typed {@see status()}: expired, revoked, unknown to the server, or invalid (the code
 * of the check that failed). Nothing here carries the key.
 */
final class DeveloperKeyAccess implements DevelopmentAccess
{
    public const string REASON = 'developer_key';
    public const int MAX_BYTES = 65536;
    private const string SCHEMA = 'larena.licensing-kept-developer-access';
    private const string DEVELOPER = '/\Adev_[0-9a-f]{16}\z/D';
    private const string PACKAGE = '/\A(\*|[a-z0-9][a-z0-9_.-]{0,99}\/[a-z0-9][a-z0-9_.-]{0,99})\z/D';
    private const string STATE = '/\A[a-z][a-z_]{0,31}\z/D';

    /** The refusals of `POST <source>/developer` that are about the key itself (the kept access is dropped). */
    public const array KEY_REFUSALS = ['developer_key_required', 'developer_key_unknown', 'developer_key_revoked', 'developer_key_expired'];

    /** Every refusal the update server may name for `/developer` (Larena Server handoff 2026-11-28). */
    public const array SERVER_REFUSALS = [...self::KEY_REFUSALS, 'product_unknown', 'license_signature_invalid', 'registration_unavailable', 'rate_limited'];

    /** @param (Closure(): DateTimeImmutable)|null $clock */
    public function __construct(
        private readonly TrustedKeys $keys,
        private readonly string $product,
        private readonly DeveloperKeyStore $store,
        private readonly string $accessPath,
        private readonly ?Closure $clock = null,
    ) {
    }

    public function reason(string $siteHost): ?string
    {
        return $this->status()->active() ? self::REASON : null;
    }

    public function hasKey(): bool
    {
        return $this->store->has();
    }

    /**
     * The key for a closed package the access lists, while the access is active; else null. For the update client's
     * download only: never to be shown or logged.
     */
    public function keyFor(string $package): ?string
    {
        $status = $this->status();

        return $status->active() && $status->access !== null && $status->access->covers($package) ? $this->store->read() : null;
    }

    public function status(): DeveloperAccessStatus
    {
        if (!$this->store->has()) {
            return new DeveloperAccessStatus(DeveloperAccessState::None, 'developer_key_missing');
        }
        $kept = JsonFile::read($this->accessPath, self::SCHEMA);
        if ($kept === null) {
            return new DeveloperAccessStatus(DeveloperAccessState::Missing, 'developer_access_missing');
        }
        $refusal = is_string($kept['refusal'] ?? null) ? $kept['refusal'] : null;
        if ($refusal !== null) {
            return match ($refusal) {
                'developer_key_revoked' => new DeveloperAccessStatus(DeveloperAccessState::Revoked, 'developer_access_revoked'),
                'developer_key_expired' => new DeveloperAccessStatus(DeveloperAccessState::Expired, 'developer_access_expired'),
                default => new DeveloperAccessStatus(DeveloperAccessState::Unknown, 'developer_key_unknown'),
            };
        }
        if (!is_string($kept['access'] ?? null) || !is_string($kept['signature'] ?? null)) {
            return new DeveloperAccessStatus(DeveloperAccessState::Invalid, 'developer_access_malformed');
        }
        try {
            $access = $this->verify(['access' => $kept['access'], 'signature' => $kept['signature']]);
        } catch (DeveloperAccessRefused $refused) {
            return new DeveloperAccessStatus(DeveloperAccessState::Invalid, $refused->reason());
        }
        $seen = self::date($kept['seen_at'] ?? null);
        $now = max($this->clock(), $access->issuedAt, $seen ?? $access->issuedAt);

        return match (true) {
            $access->state === 'revoked' => new DeveloperAccessStatus(DeveloperAccessState::Revoked, 'developer_access_revoked', $access),
            $access->state !== 'active', $now >= $access->validUntil => new DeveloperAccessStatus(DeveloperAccessState::Expired, 'developer_access_expired', $access),
            default => new DeveloperAccessStatus(DeveloperAccessState::Active, 'developer_access_active', $access),
        };
    }

    /**
     * The server's answer as JSON text: `{access, signature}`, with `signature` as the detached signature text or the
     * same object.
     *
     * @return array{access: string, signature: string}
     */
    public static function envelope(string $json): array
    {
        if ($json === '' || strlen($json) > self::MAX_BYTES) {
            throw new DeveloperAccessRefused('developer_access_malformed');
        }
        $data = self::json($json, 8);
        $signature = $data['signature'] ?? null;
        if (is_array($signature) && !array_is_list($signature)) {
            $signature = json_encode($signature, JSON_UNESCAPED_SLASHES);
        }
        if (!is_string($data['access'] ?? null) || $data['access'] === '' || !is_string($signature)) {
            throw new DeveloperAccessRefused('developer_access_malformed');
        }

        return ['access' => $data['access'], 'signature' => $signature];
    }

    /**
     * Verifies the signature and reads the access. Refusals: `developer_access_malformed`, `developer_access_unsupported`,
     * `developer_access_signature_malformed`, `developer_access_key_revoked`, `developer_access_key_unknown`,
     * `developer_access_signature_invalid`, `developer_access_other_product`, `developer_access_from_future` (with `$now`).
     *
     * @param array{access: string, signature: string} $envelope
     */
    public function verify(array $envelope, ?DateTimeImmutable $now = null): VerifiedDeveloperAccess
    {
        $bytes = $envelope['access'];
        $signature = self::json($envelope['signature'], 4, 'developer_access_signature_malformed');
        $keyId = $signature['key_id'] ?? null;
        $encoded = $signature['signature'] ?? null;
        if (!is_string($keyId) || preg_match(TrustedKeys::KEY_ID, $keyId) !== 1 || !is_string($encoded)) {
            throw new DeveloperAccessRefused('developer_access_signature_malformed');
        }
        if ($this->keys->isRevoked($keyId)) {
            throw new DeveloperAccessRefused('developer_access_key_revoked');
        }
        $key = $this->keys->key($keyId);
        if ($key === null) {
            throw new DeveloperAccessRefused('developer_access_key_unknown');
        }
        $raw = base64_decode($encoded, true);
        if (!is_string($raw) || strlen($raw) !== SODIUM_CRYPTO_SIGN_BYTES || !sodium_crypto_sign_verify_detached($raw, $bytes, $key)) {
            throw new DeveloperAccessRefused('developer_access_signature_invalid');
        }

        $data = self::json($bytes, 8);
        if (($data['schema'] ?? null) !== 'larena.developer-access' || ($data['schema_version'] ?? null) !== 1) {
            throw new DeveloperAccessRefused('developer_access_unsupported');
        }
        foreach (['developer_id', 'client', 'product', 'state', 'issued_at', 'valid_until'] as $field) {
            if (!is_string($data[$field] ?? null) || trim($data[$field]) === '') {
                throw new DeveloperAccessRefused('developer_access_malformed');
            }
        }
        if ($data['product'] !== $this->product) {
            throw new DeveloperAccessRefused('developer_access_other_product');
        }
        if (preg_match(self::DEVELOPER, $data['developer_id']) !== 1 || preg_match(self::STATE, $data['state']) !== 1 || strlen($data['client']) > 128) {
            throw new DeveloperAccessRefused('developer_access_malformed');
        }
        $packages = $data['packages'] ?? null;
        if (!is_array($packages) || !array_is_list($packages) || $packages === []) {
            throw new DeveloperAccessRefused('developer_access_malformed');
        }
        foreach ($packages as $package) {
            if (!is_string($package) || preg_match(self::PACKAGE, $package) !== 1) {
                throw new DeveloperAccessRefused('developer_access_malformed');
            }
        }
        $issuedAt = self::date($data['issued_at']);
        $validUntil = self::date($data['valid_until']);
        if ($issuedAt === null || $validUntil === null || $validUntil < $issuedAt) {
            throw new DeveloperAccessRefused('developer_access_malformed');
        }
        if ($now !== null && $issuedAt->getTimestamp() > $now->getTimestamp() + SnapshotVerifier::CLOCK_SKEW_SECONDS) {
            throw new DeveloperAccessRefused('developer_access_from_future');
        }

        return new VerifiedDeveloperAccess($keyId, $data['developer_id'], $data['client'], $data['product'],
            array_values(array_unique($packages)), $data['state'], $issuedAt, $validUntil);
    }

    /** Takes the server's answer after checking it; the kept access stays when it is refused. */
    public function accept(string $json): VerifiedDeveloperAccess
    {
        $now = $this->clock();
        $envelope = self::envelope($json);
        $access = $this->verify($envelope, $now);
        $this->write(['access' => $envelope['access'], 'signature' => $envelope['signature'], 'seen_at' => $this->seenAt($now)]);

        return $access;
    }

    /**
     * The server named a refusal about the key itself ({@see KEY_REFUSALS}): the kept access is dropped and the
     * refusal kept, so the site stops being a development copy at once. Other refusals change nothing.
     */
    public function refused(string $code): void
    {
        if (in_array($code, self::KEY_REFUSALS, true)) {
            $this->write(['refusal' => $code, 'seen_at' => $this->seenAt($this->clock())]);
        }
    }

    /** Notes the current time as seen (a failed refresh), so a clock set back later gains nothing. */
    public function markSeen(): void
    {
        $kept = JsonFile::read($this->accessPath, self::SCHEMA);
        if ($kept !== null) {
            $now = $this->clock();
            $seen = self::date($kept['seen_at'] ?? null);
            if ($seen === null || $now > $seen) {
                $kept['seen_at'] = $now->format(DATE_ATOM);
                unset($kept['schema'], $kept['schema_version']);
                $this->write($kept);
            }
        }
    }

    /** Drops the kept access (a new key needs its own). */
    public function forgetAccess(): void
    {
        if (is_link($this->accessPath) || is_file($this->accessPath)) {
            @unlink($this->accessPath);
        }
    }

    /** «Забыть ключ»: the key and its access are removed; the site is no longer a development copy by key. */
    public function forget(): void
    {
        $this->store->forget();
        $this->forgetAccess();
    }

    /** @param array<string, mixed> $data */
    private function write(array $data): void
    {
        if (!JsonFile::write($this->accessPath, self::SCHEMA, $data)) {
            throw new DeveloperAccessRefused('developer_access_unwritable');
        }
    }

    private function seenAt(DateTimeImmutable $now): string
    {
        $kept = JsonFile::read($this->accessPath, self::SCHEMA);
        $seen = $kept === null ? null : self::date($kept['seen_at'] ?? null);

        return ($seen !== null && $seen > $now ? $seen : $now)->format(DATE_ATOM);
    }

    private static function date(mixed $value): ?DateTimeImmutable
    {
        $date = is_string($value) ? DateTimeImmutable::createFromFormat(DATE_ATOM, $value) : false;
        if ($date === false || $date->format(DATE_ATOM) !== $value) {
            return null;
        }

        return $date->setTimezone(new DateTimeZone('UTC'));
    }

    /** @return array<string, mixed> */
    private static function json(string $text, int $depth, string $code = 'developer_access_malformed'): array
    {
        try {
            $data = json_decode($text, true, $depth, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new DeveloperAccessRefused($code);
        }
        if (!is_array($data) || ($data !== [] && array_is_list($data))) {
            throw new DeveloperAccessRefused($code);
        }

        return $data;
    }

    private function clock(): DateTimeImmutable
    {
        return ($this->clock !== null ? ($this->clock)() : new DateTimeImmutable())->setTimezone(new DateTimeZone('UTC'));
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['product' => $this->product, 'access_path' => $this->accessPath, 'key' => $this->store->has() ? '[set]' : null];
    }
}
