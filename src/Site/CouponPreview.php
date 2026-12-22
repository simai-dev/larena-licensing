<?php

declare(strict_types=1);

namespace Larena\Licensing\Site;

use DateTimeImmutable;

/**
 * What step 1 of a coupon came to ({@see SiteCoupon::check()}, owner 2026-11-30, N2): checked — what the coupon would give,
 * nothing spent — or refused with a reason (`larena-licensing::licensing.licence.reasons.<code>`).
 *
 * `confirmation` is the server's short-lived token for step 2, bound to this site and coupon; it is handed only to the
 * confirm form of the same page and never kept, logged or audited. A server that cannot check yet answers with
 * `coupon_check_unsupported`: `done`, no token and nothing known about what the coupon gives — the page says the coupon
 * would be spent at once and still asks before spending it.
 */
final readonly class CouponPreview
{
    public const array MODES = ['granted', 'renewed', 'changed'];

    public function __construct(
        public bool $done,
        public string $reasonCode,
        public bool $requested = false,
        /** granted (a new addon or licence), renewed (a later end), changed (another offer); null when not known. */
        public ?string $mode = null,
        public ?string $offer = null,
        /** The offer's own name from the server (words only, already checked to be short and printable). */
        public ?string $title = null,
        public ?DateTimeImmutable $endsAt = null,
        #[\SensitiveParameter] public ?string $confirmation = null,
        public ?DateTimeImmutable $expiresAt = null,
        /** The server's own code of a refusal this site has no words for (`coupon_refused_code`), checked to be a code. */
        public string $detail = '',
    ) {
    }

    /** Whether step 2 goes with a confirmation (false: a server that cannot check yet, the coupon is spent at once). */
    public function confirmed(): bool
    {
        return $this->done && $this->confirmation !== null;
    }

    public function wordsKey(): string
    {
        return LicenceActionResult::WORDS . $this->reasonCode;
    }

    /** @return array{done: bool, reason_code: string, requested: bool, detail: string, mode: ?string, offer: ?string, ends_at: ?string, expires_at: ?string} */
    public function toArray(): array
    {
        // Never the token.
        return ['done' => $this->done, 'reason_code' => $this->reasonCode, 'requested' => $this->requested, 'detail' => $this->detail, 'mode' => $this->mode,
            'offer' => $this->offer, 'ends_at' => $this->endsAt?->format(DATE_ATOM), 'expires_at' => $this->expiresAt?->format(DATE_ATOM)];
    }
}
