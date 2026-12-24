<?php

declare(strict_types=1);

namespace Larena\Licensing\Site;

use RuntimeException;

/**
 * Fetches the site's snapshot envelope the way larena/update's ReleaseSource::entitlement() does: `GET
 * <source>/entitlement` on each HTTPS update source in order (not github.com, not a folder), with the site key as
 * `Authorization: Bearer`, no redirects, at most 64 KiB, within the update client's timeouts. The update server
 * asks the registration server and returns its signed envelope as is.
 *
 * A trial («Попробовать бесплатно») goes the same way: `POST <source>/trial` with JSON `{"capability": "<id>"}`; the
 * answer is the same signed envelope, or `{"error": "<code>"}` ({@see trial()}); a coupon the same way, `POST
 * <source>/coupon` with `{"code": "<coupon>"}` ({@see redeem()}); the addons on sale with `GET <source>/addons`
 * ({@see addons()}).
 *
 * The site key never goes into an address, a reason or an error. Failures are a RuntimeException with a stable code:
 * `licensing_site_key_missing`, `licensing_source_missing`, `licensing_refresh_refused` (401/403),
 * `licensing_refresh_not_found` (404), `license_signature_invalid` (the update server's own refusal of a licence it could
 * not verify), `licensing_refresh_failed`.
 */
final readonly class SnapshotSource
{
    private ?string $siteKey;

    /**
     * @param list<string> $sources
     * @param \Closure(string, array<string,string>, int, int, int, ?string=): array{0:int,1:string} $get url, headers,
     *        timeout, connect timeout, byte limit and, for a POST, its JSON body → status and body; throws on a network
     *        failure
     */
    public function __construct(
        private array $sources,
        #[\SensitiveParameter] ?string $siteKey,
        private \Closure $get,
        private int $timeoutSeconds = 60,
        private int $connectTimeoutSeconds = 15,
    ) {
        $siteKey = $siteKey === null ? '' : trim($siteKey);
        $this->siteKey = $siteKey !== '' && preg_match('/\A[\x21-\x7e]{1,4096}\z/D', $siteKey) === 1 ? $siteKey : null;
    }

    public function hasSiteKey(): bool
    {
        return $this->siteKey !== null;
    }

    public function fetch(): string
    {
        if ($this->siteKey === null) {
            throw new RuntimeException('licensing_site_key_missing');
        }
        $failure = null;
        foreach ($this->servers() as $source) {
            try {
                [$status, $body] = ($this->get)($source . '/entitlement', ['Authorization' => 'Bearer ' . $this->siteKey],
                    min(60, max(1, $this->timeoutSeconds)), max(1, $this->connectTimeoutSeconds), SnapshotVerifier::MAX_BYTES);
            } catch (\Throwable) {
                $failure ??= 'licensing_refresh_failed';
                continue;
            }
            if ($status >= 200 && $status < 300) {
                return $body;
            }
            $failure = match ($status) {
                401, 403 => 'licensing_refresh_refused',
                404 => $failure ?? 'licensing_refresh_not_found',
                500, 502, 503 => $failure ?? (self::errorCode($body) === 'license_signature_invalid' ? 'license_signature_invalid' : 'licensing_refresh_failed'),
                default => $failure ?? 'licensing_refresh_failed',
            };
        }

        throw new RuntimeException($failure ?? 'licensing_source_missing');
    }

    /**
     * Asks the update server for a trial of one capability: `POST <source>/trial`, the site key as for the snapshot,
     * JSON `{"capability": "<id>"}`. Returns the envelope text of a 2xx answer (to be verified like a refresh).
     *
     * A refusal the server names (`{"error": code}` with one of {@see SiteTrial::SERVER_REFUSALS}) is the answer: it is
     * a {@see TrialRefused} at once and no other source is asked. A network failure or an unnamed answer tries the next
     * source; when none answers, a RuntimeException `trial_request_failed` (or `licensing_source_missing`,
     * `licensing_site_key_missing`).
     */
    public function trial(string $capability): string
    {
        return $this->post('/trial', ['capability' => $capability], SiteTrial::SERVER_REFUSALS,
            static fn (string $code): \RuntimeException => new TrialRefused($code), 'trial_request_failed');
    }

    /**
     * Redeems a coupon for this site (Larena Server's shape of 2026-11-26, «Лицензия и обновления» → «Дополнения»):
     * `POST <source>/coupon`, the site key as for the snapshot, JSON `{"code": "<coupon>"}`. The answer is the same signed
     * envelope as `/entitlement`, now with what the coupon gave, plus an unsigned `coupon` note; a refusal the server
     * names ({@see SiteCoupon::SERVER_REFUSALS}) is a {@see CouponRefused} at once, and so is one this site does not know
     * yet ({@see unknownRefusal()}). A network failure or any other answer tries the next source. Such a server may have
     * spent the coupon without saying so: after it only a 2xx counts, no refusal of another server proves the coupon
     * unspent, and without one it is a RuntimeException `coupon_redeem_unanswered`. When every server just lacks the address
     * (404), nothing was spent: `coupon_request_failed` (or `licensing_source_missing`, `licensing_site_key_missing`).
     */
    public function redeem(#[\SensitiveParameter] string $coupon, #[\SensitiveParameter] ?string $confirmation = null): string
    {
        // Step 2 of two (owner 2026-11-30, N2): with the confirmation of {@see check()}; without one only for a server that
        // cannot check yet (the step before it said `coupon_check_unsupported`).
        $payload = ['code' => $coupon] + ($confirmation !== null ? ['confirmation' => $confirmation] : []);

        return $this->post('/coupon', $payload, SiteCoupon::SERVER_REFUSALS,
            static fn (string $code): \RuntimeException => new CouponRefused($code), 'coupon_request_failed', null, true, 'coupon_redeem_unanswered');
    }

    /**
     * Step 1 of a coupon (owner 2026-11-30, N2): `POST <source>/coupon/check`, the site key as for the snapshot, JSON
     * `{"code": "<coupon>"}`. Nothing is spent: the answer (a `larena.coupon-check`, see {@see SiteCoupon::check()}) says
     * what the coupon would give and carries a short-lived confirmation bound to this site and coupon. A refusal the
     * server names ({@see SiteCoupon::CHECK_REFUSALS}) is a {@see CouponRefused} at once; a server without the address
     * (404 from every server) is `coupon_check_unsupported`; when none answers, `coupon_request_failed` (nothing was spent).
     */
    public function check(#[\SensitiveParameter] string $coupon): string
    {
        return $this->post('/coupon/check', ['code' => $coupon], SiteCoupon::CHECK_REFUSALS,
            static fn (string $code): \RuntimeException => new CouponRefused($code), 'coupon_request_failed', 'coupon_check_unsupported', true);
    }

    /**
     * The addons the server offers this site (`GET <source>/addons`, the site key as for the snapshot): the body of the
     * first 2xx answer, a `larena.addon-list` that {@see AddonList::parse()} reads. Not signed: a display list only.
     * Failures: `addons_request_failed`, `licensing_source_missing`, `licensing_site_key_missing`.
     */
    public function addons(): string
    {
        if ($this->siteKey === null) {
            throw new RuntimeException('licensing_site_key_missing');
        }
        $failure = null;
        foreach ($this->servers() as $source) {
            try {
                [$status, $body] = ($this->get)($source . '/addons', ['Authorization' => 'Bearer ' . $this->siteKey],
                    min(60, max(1, $this->timeoutSeconds)), max(1, $this->connectTimeoutSeconds), SnapshotVerifier::MAX_BYTES);
            } catch (\Throwable) {
                $failure = 'addons_request_failed';
                continue;
            }
            if ($status >= 200 && $status < 300) {
                return $body;
            }
            $failure = 'addons_request_failed';
        }

        throw new RuntimeException($failure ?? 'licensing_source_missing');
    }

    /**
     * The partner developer key's signed access (Specs §5.6, Larena Server contract S5): `POST <source>/developer`, the
     * developer key (not the site key) as `Authorization: Bearer`, no body. Returns the `{access, signature}` text of the
     * first 2xx answer, to be verified by {@see DeveloperKeyAccess::accept()}. A refusal the server names
     * ({@see DeveloperKeyAccess::SERVER_REFUSALS}) is a {@see DeveloperAccessRefused} at once; a network failure or an
     * unnamed answer tries the next source; when none answers, a RuntimeException `developer_request_failed` (or
     * `licensing_source_missing`). The key never goes into an address, a reason or an error.
     */
    public function developer(#[\SensitiveParameter] string $developerKey): string
    {
        $developerKey = trim($developerKey);
        if (!DeveloperKeyStore::valid($developerKey)) {
            throw new DeveloperAccessRefused('developer_key_invalid');
        }
        $failure = null;
        foreach ($this->servers() as $source) {
            try {
                [$status, $answer] = ($this->get)($source . '/developer', ['Authorization' => 'Bearer ' . $developerKey],
                    min(60, max(1, $this->timeoutSeconds)), max(1, $this->connectTimeoutSeconds), DeveloperKeyAccess::MAX_BYTES, '');
            } catch (\Throwable) {
                $failure = 'developer_request_failed';
                continue;
            }
            if ($status >= 200 && $status < 300) {
                return $answer;
            }
            $code = self::errorCode($answer);
            if ($code !== null && in_array($code, DeveloperKeyAccess::SERVER_REFUSALS, true)) {
                throw new DeveloperAccessRefused($code);
            }
            $failure = 'developer_request_failed';
        }

        throw new RuntimeException($failure ?? 'licensing_source_missing');
    }

    /**
     * One JSON POST to each update server in turn until one answers 2xx (its body returned) or names a refusal.
     *
     * @param array<string, string>                 $payload
     * @param list<string>                          $refusals the codes the server may name instead of a snapshot
     * @param \Closure(string): \RuntimeException  $refused
     * @param ?string                               $missing the failure when every server answers 404 (an address they lack)
     * @param bool                                  $coupon  a refusal outside `$refusals` is a {@see CouponRefused} too
     * @param ?string                               $unsure  the failure after a server that may have done it and did not say
     *                                                       (default `$failed`); then only a 2xx of another server is an answer
     */
    private function post(string $path, array $payload, array $refusals, \Closure $refused, string $failed, ?string $missing = null, bool $coupon = false, ?string $unsure = null): string
    {
        if ($this->siteKey === null) {
            throw new RuntimeException('licensing_site_key_missing');
        }
        $body = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $failure = null;
        foreach ($this->servers() as $source) {
            try {
                [$status, $answer] = ($this->get)($source . $path, ['Authorization' => 'Bearer ' . $this->siteKey, 'Content-Type' => 'application/json'],
                    min(60, max(1, $this->timeoutSeconds)), max(1, $this->connectTimeoutSeconds), SnapshotVerifier::MAX_BYTES, $body);
            } catch (\Throwable) {
                $failure = $unsure ?? $failed;
                continue;
            }
            if ($status >= 200 && $status < 300) {
                return $answer;
            }
            if ($unsure !== null && $failure === $unsure) {
                continue;
            }
            $code = self::errorCode($answer);
            if ($code !== null && in_array($code, $refusals, true)) {
                throw $refused($code);
            }
            // Unknown words count only while every server before this one just lacked the address.
            if ($coupon && ($failure !== $failed || $unsure !== null) && ($unknown = self::unknownRefusal($status, $answer)) !== null) {
                throw $unknown;
            }
            // An address this server does not have yet (`$missing`), unless another server answers it.
            $failure = match (true) {
                $status !== 404 => $unsure ?? $failed,
                $missing !== null && ($failure === null || $failure === $missing) => $missing,
                default => $failed,
            };
        }

        throw new RuntimeException($failure ?? 'licensing_source_missing');
    }

    /**
     * The update servers among the sources: HTTPS, not github.com (public releases know no site), not a folder.
     *
     * @return list<string>
     */
    private function servers(): array
    {
        $servers = [];
        foreach ($this->sources as $source) {
            $source = rtrim(trim($source), '/');
            $host = strtolower((string) parse_url($source, PHP_URL_HOST));
            if (strtolower((string) parse_url($source, PHP_URL_SCHEME)) !== 'https' || $host === '' || $host === 'github.com' || str_ends_with($host, '.github.com')) {
                continue;
            }
            $servers[] = $source;
        }

        return $servers;
    }

    /**
     * A coupon refusal this site has no words for yet, or null when the answer is not surely the server's refusal. Only then
     * may the check say the coupon is not spent (a redemption never says it of a code it does not know), so it is read narrowly: a status the update server refuses with (its
     * failures after a coupon is spent are 5xx; 404 is an address it lacks) and a body of `{"error": "<text>"}` alone, the
     * shape of its refusals — not a page, nor a framework's or a proxy's error with more in it. 400 is also what it
     * answers when something unexpected broke, with that error's text: there only a real code is a refusal.
     */
    private static function unknownRefusal(int $status, string $body): ?CouponRefused
    {
        if (!in_array($status, [400, 403, 409, 410, 422, 428], true) || strlen($body) > 4096) {
            return null;
        }
        $data = json_decode($body, true, 4);
        if (!is_array($data) || array_keys($data) !== ['error'] || !is_string($data['error']) || $data['error'] === '') {
            return null;
        }
        $code = self::errorCode($body);

        return $code === null && $status === 400 ? null : CouponRefused::unknown($code);
    }

    /** The `error` code of a refusal body `{"error": "<code>"}`, or null. */
    private static function errorCode(string $body): ?string
    {
        if ($body === '' || strlen($body) > 4096) {
            return null;
        }
        $data = json_decode($body, true, 4);
        $code = is_array($data) ? ($data['error'] ?? null) : null;

        return is_string($code) && preg_match('/\A[a-z][a-z0-9_]{0,63}\z/D', $code) === 1 ? $code : null;
    }

    /**
     * The real transport over ext-curl: HTTPS only, TLS verified, no redirects, the body cut at the limit. A body
     * makes it a POST of that JSON; without one it is a GET.
     *
     * @return \Closure(string, array<string,string>, int, int, int, ?string=): array{0:int,1:string}
     */
    public static function curl(string $userAgent = 'larena-licensing'): \Closure
    {
        return static function (string $url, array $headers, int $timeout, int $connectTimeout, int $limit, ?string $post = null) use ($userAgent): array {
            if (!function_exists('curl_init')) {
                throw new RuntimeException('licensing_http_unavailable');
            }
            $lines = ['User-Agent: ' . $userAgent, 'Accept: application/json'];
            foreach ($headers as $name => $value) {
                if (preg_match('/\A[A-Za-z0-9-]{1,64}\z/D', $name) !== 1 || preg_match('/[\r\n]/', $value) === 1) {
                    throw new RuntimeException('licensing_http_header_invalid');
                }
                $lines[] = $name . ': ' . $value;
            }
            $body = '';
            $tooLarge = false;
            $handle = curl_init($url);
            curl_setopt_array($handle, ($post !== null ? [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $post] : [CURLOPT_HTTPGET => true]) + [
                CURLOPT_HTTPHEADER => $lines,
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_CONNECTTIMEOUT => $connectTimeout,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_MAXFILESIZE => $limit,
                CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use ($limit, &$body, &$tooLarge): int {
                    if (strlen($body) + strlen($chunk) > $limit) {
                        $tooLarge = true;

                        return 0;
                    }
                    $body .= $chunk;

                    return strlen($chunk);
                },
            ]);
            $ok = curl_exec($handle);
            $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
            $error = curl_errno($handle);
            if ($tooLarge || $ok === false || $error !== 0) {
                throw new RuntimeException('licensing_refresh_failed');
            }

            return [$status, $body];
        };
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['sources' => $this->sources, 'site_key' => $this->siteKey === null ? null : '[set]'];
    }
}
