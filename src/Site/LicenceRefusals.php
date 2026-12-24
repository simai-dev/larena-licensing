<?php

declare(strict_types=1);

namespace Larena\Licensing\Site;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use Throwable;

/**
 * Why the site last did not get its licence: a stable code, who refused and when, kept next to the snapshot
 * (`last-refusal.json`) for «Лицензия» until an answer is accepted, and one line of it in the application's log.
 * Never the coupon, a key, a signature or the answer. A file or a log that cannot be written changes nothing for the
 * caller: the refusal itself stays the answer.
 */
final readonly class LicenceRefusals
{
    /** Who refused: the site itself (its checks, its storage, its settings), the update server, or nobody answered. */
    public const string SITE = 'site';
    public const string SERVER = 'server';
    public const string NO_ANSWER = 'no_answer';

    /** Codes with words of their own (`licensing.licence.refusals.<code>`); any other has the words of `other`. */
    public const array SAID = [
        'licensing_key_unknown', 'licensing_key_revoked', 'licensing_signature_invalid', 'licensing_signature_malformed',
        'licensing_snapshot_other_site', 'licensing_snapshot_older_than_kept', 'licensing_snapshot_from_future', 'licensing_store_unwritable',
        ...self::SOURCE_FAILURES,
    ];

    /** What {@see SnapshotSource::fetch()} may end with; anything else it throws is `licensing_refresh_failed`. */
    private const array SOURCE_FAILURES = [
        'license_signature_invalid', 'licensing_refresh_refused', 'licensing_refresh_not_found', 'licensing_refresh_failed',
        'licensing_source_missing', 'licensing_site_key_missing',
    ];

    private const string SCHEMA = 'larena.licensing-last-refusal';
    private const string CODE = '/\A[a-z][a-z0-9_]{0,63}\z/D';

    /** @param (Closure(array{operation: string, reason: string, refused_by: string}): void)|null $log writes a line to the application's log */
    public function __construct(private string $path, private ?Closure $log = null)
    {
    }

    /** The code of a refresh that failed: the site's own refusal of the answer, or the source's. */
    public static function code(RuntimeException $failure): string
    {
        $code = $failure->getMessage();

        return $failure instanceof SnapshotRefused || in_array($code, self::SOURCE_FAILURES, true) ? $code : 'licensing_refresh_failed';
    }

    public static function by(string $code): string
    {
        return match (true) {
            in_array($code, ['licensing_refresh_failed', 'coupon_redeem_unanswered', 'developer_request_failed'], true) => self::NO_ANSWER,
            in_array($code, ['licensing_refresh_refused', 'licensing_refresh_not_found'], true) => self::SERVER,
            // The site's own codes begin with `licensing_`, those of the developer access's check with `developer_access_`.
            str_starts_with($code, 'licensing_'), str_starts_with($code, 'developer_access_') => self::SITE,
            default => self::SERVER,
        };
    }

    public function keep(string $code, DateTimeImmutable $at): void
    {
        try {
            JsonFile::write($this->path, self::SCHEMA, ['code' => $code, 'at' => $at->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM)]);
        } catch (Throwable) {
        }
    }

    public function log(string $operation, string $code): void
    {
        try {
            $this->log?->__invoke(['operation' => $operation, 'reason' => $code, 'refused_by' => self::by($code)]);
        } catch (Throwable) {
        }
    }

    /** An answer was accepted: there is nothing to say any more. */
    public function forget(): void
    {
        if (is_file($this->path) && !is_link($this->path)) {
            @unlink($this->path);
        }
    }

    /** @return array{code: string, by: string, at: string}|null */
    public function last(): ?array
    {
        $data = JsonFile::read($this->path, self::SCHEMA);
        $code = $data['code'] ?? null;
        $at = is_string($data['at'] ?? null) ? DateTimeImmutable::createFromFormat(DATE_ATOM, $data['at']) : false;

        return is_string($code) && preg_match(self::CODE, $code) === 1 && $at !== false
            ? ['code' => $code, 'by' => self::by($code), 'at' => $at->format(DATE_ATOM)] : null;
    }
}
