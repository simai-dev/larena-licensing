<?php

declare(strict_types=1);

namespace Larena\Licensing\Site;

use Closure;
use DateTimeImmutable;
use RuntimeException;

/**
 * A coupon entered on «Дополнения» (owner 2026-11-26: sales through an external shop, CRM or invoice, plus coupons),
 * in the shape Larena Server proposed on 2026-11-26 (msg-2cbd7406bf21401f811f), behind {@see SnapshotSource::redeem()}:
 *
 * - in two steps (owner 2026-11-30, N2): {@see check()} — `POST …/coupon/check` `{"code"}` says what the coupon would give,
 *   spends nothing and hands a confirmation for 10 minutes; then {@see redeem()} with that confirmation;
 * - `POST <update server>/r/<product>[/<channel>]/coupon`, the site key as `Authorization: Bearer`, JSON
 *   `{"code": "<coupon>", "confirmation": "<token>"}` (the server accepts spaces and lower case; without `confirmation`
 *   only for a server that cannot check yet);
 * - 200: the same signed envelope as `/entitlement`, already with what the coupon gave (an addon's capabilities and
 *   `updates_until[<package>]`, or the main licence), plus an unsigned note `coupon: {mode: granted|renewed, offer, ends_at}`;
 * - otherwise `{"error": code}`, one of {@see SERVER_REFUSALS}; a refusal not on that list is said to be one, with its code
 *   (`coupon_refused_code`, `coupon_refused`; at step 2 `coupon_redeem_refused_code`, `coupon_redeem_refused`: what a code
 *   the site does not know did to the coupon is not known either), and is never taken for a lost connection;
 * - no answer to step 2 (a lost connection, a 5xx): the coupon may be spent, said so (`coupon_redeem_unanswered`); so is
 *   `registration_unavailable` there: the update server says it too when it lost the registration server's answer. Its
 *   `license_signature_invalid` there comes after the coupon is spent: `coupon_answer_refused`, as a forged answer;
 * - before step 2 the site refreshes its licence as usual ({@see SiteLicensing::refresh()}) and sends the coupon only when
 *   that answer was accepted and kept: a site that cannot take the server's answer would lose what the coupon gave.
 *   Otherwise `coupon_not_sent`, the reason in `detail`: the coupon is surely unspent.
 *
 * The envelope is verified exactly like a refresh and kept only when it verifies; the unsigned note only feeds the words.
 * Answered here without a request: a coupon that cannot be one (`coupon_malformed`), no site key (`site_key_required`).
 * Unlike a trial, a coupon is redeemed on a test address too: it belongs to the site key's licence, which the live site
 * shares. The coupon is never written anywhere: not in a reason, the audit or a log.
 */
final readonly class SiteCoupon
{
    /** What a coupon may look like before it is sent: printable, 4 to 128 characters (spaces allowed). */
    public const string FORMAT = '/\A[\x21-\x7e](?:[\x20-\x7e]{2,126})[\x21-\x7e]\z/D';

    /** An offer id as the server names it. */
    private const string OFFER = '/\A[a-z0-9][a-z0-9._-]{0,63}\z/D';

    /** What the server may answer to step 1 instead of what the coupon gives. */
    public const array CHECK_REFUSALS = [
        'site_key_required', 'site_key_unknown', 'product_unknown', 'coupon_unknown', 'coupon_already_redeemed',
        'coupon_product_mismatch', 'license_revoked', 'rate_limited', 'registration_unavailable',
        // The coupon does not fit the licence the site holds, or would end it later than the server allows ahead: refused
        // before anything is spent (larena-server-registration Coupons::spend(), one transaction).
        'license_offer_differs', 'license_term_exceeds_offer',
        // Its offer is off sale. The registration server stopped refusing for this on 2026-12-11 (a retired offer honours
        // its coupons); the update server still passes the code on, so an older server's answer has words.
        'coupon_offer_retired',
    ];

    /** What the server may answer to step 2 instead of a snapshot. */
    public const array SERVER_REFUSALS = [
        ...self::CHECK_REFUSALS, 'license_signature_invalid',
        // The confirmation of step 1: unknown or for another site or coupon, past its 10 minutes, missing (a server that
        // no longer takes a coupon in one step), or what the coupon gives changed since the check.
        'coupon_confirmation_invalid', 'coupon_confirmation_expired', 'coupon_confirmation_required', 'coupon_changed',
    ];

    /** What a confirmation token may look like (opaque to the site). */
    public const string CONFIRMATION = '/\A[A-Za-z0-9._~-]{16,256}\z/D';

    /** Every reason a coupon can end with, each with words in ru and en. */
    public const array REASONS = [
        'coupon_granted', 'coupon_renewed', 'coupon_changed_offer', 'coupon_checked', 'coupon_check_unsupported', 'coupon_check_invalid',
        'coupon_malformed', 'licensing_source_missing', 'coupon_request_failed', 'coupon_not_sent', ...self::MAYBE_SPENT, 'coupon_refused', 'coupon_refused_code', ...self::SERVER_REFUSALS,
    ];

    /** The coupon was sent and may be spent: never entered again, the ordinary refresh brings what it gave. */
    public const array MAYBE_SPENT = ['coupon_redeem_unanswered', 'coupon_answer_refused', 'coupon_redeem_refused', 'coupon_redeem_refused_code'];

    /** @param Closure(): SnapshotSource $source */
    public function __construct(private SiteLicensing $licensing, private Closure $source)
    {
    }

    /**
     * Step 1 (owner 2026-11-30, N2): asks the server what the coupon would give; nothing is spent or kept. The answer:
     *
     * `{"schema": "larena.coupon-check", "mode": "granted|renewed|changed", "offer": "<id>", "title": "<words>"?,
     *   "ends_at": "<ATOM>"?, "confirmation": "<token>", "expires_at": "<ATOM, at most 10 minutes on>"}`
     *
     * An answer of another shape is `coupon_check_invalid` (nothing spent); a server without the check is
     * `coupon_check_unsupported` (done, no token: the page warns that the coupon is spent at once).
     */
    public function check(#[\SensitiveParameter] string $coupon, ?DateTimeImmutable $now = null): CouponPreview
    {
        $coupon = trim($coupon);
        if (preg_match(self::FORMAT, $coupon) !== 1) {
            return new CouponPreview(false, 'coupon_malformed');
        }
        $source = ($this->source)();
        if (!$source->hasSiteKey()) {
            return new CouponPreview(false, 'site_key_required');
        }
        try {
            $answer = $source->check($coupon);
        } catch (CouponRefused $refused) {
            return new CouponPreview(false, $refused->reason(), true, detail: $refused->detail);
        } catch (RuntimeException $failure) {
            $reason = in_array($failure->getMessage(), ['licensing_source_missing', 'coupon_check_unsupported'], true) ? $failure->getMessage() : 'coupon_request_failed';

            return new CouponPreview($reason === 'coupon_check_unsupported', $reason, true);
        }

        return self::preview($answer, $now ?? new DateTimeImmutable());
    }

    public function redeem(#[\SensitiveParameter] string $coupon, #[\SensitiveParameter] ?string $confirmation = null): LicenceActionResult
    {
        $coupon = trim($coupon);
        if (preg_match(self::FORMAT, $coupon) !== 1) {
            return new LicenceActionResult(false, 'coupon_malformed');
        }
        if ($confirmation !== null && preg_match(self::CONFIRMATION, $confirmation) !== 1) {
            return new LicenceActionResult(false, 'coupon_confirmation_invalid');
        }
        $source = ($this->source)();
        if (!$source->hasSiteKey()) {
            return new LicenceActionResult(false, 'site_key_required');
        }
        try {
            $this->licensing->refresh($source, 'coupon_check_before_redeem');
        } catch (RuntimeException $failure) {
            return new LicenceActionResult(false, 'coupon_not_sent', true, LicenceRefusals::code($failure));
        }
        try {
            $answer = $source->redeem($coupon, $confirmation);
        } catch (CouponRefused $refused) {
            return match ($refused->reason()) {
                'registration_unavailable' => $this->maybeSpent('coupon_redeem_unanswered'),
                'license_signature_invalid' => $this->maybeSpent('coupon_answer_refused', $refused->reason()),
                'coupon_refused' => $this->maybeSpent('coupon_redeem_refused'),
                'coupon_refused_code' => $this->maybeSpent('coupon_redeem_refused_code', $refused->detail),
                default => new LicenceActionResult(false, $refused->reason(), true, $refused->detail),
            };
        } catch (RuntimeException $failure) {
            // Unlike the check, a server that did not answer here may have spent the coupon (`coupon_redeem_unanswered`).
            $reason = in_array($failure->getMessage(), ['licensing_source_missing', 'coupon_redeem_unanswered'], true) ? $failure->getMessage() : 'coupon_request_failed';

            return $reason === 'coupon_redeem_unanswered' ? $this->maybeSpent($reason) : new LicenceActionResult(false, $reason, true);
        }
        try {
            $this->licensing->accept($answer, SnapshotStore::REFRESH);
        } catch (SnapshotRefused $refused) {
            return $this->maybeSpent('coupon_answer_refused', $refused->reason());
        } catch (RuntimeException) {
            return $this->maybeSpent('coupon_answer_refused', 'licensing_store_unwritable');
        }
        $note = self::note($answer);

        $reason = match ($note['mode']) {
            'renewed' => 'coupon_renewed',
            'changed' => 'coupon_changed_offer',
            default => 'coupon_granted',
        };

        return new LicenceActionResult(true, $reason, true, '', $note['offer'], $note['ends_at']);
    }

    /** The coupon left the site and its licence did not arrive: logged; a refused answer is also what «Лицензия» shows. */
    private function maybeSpent(string $reason, string $detail = ''): LicenceActionResult
    {
        $this->licensing->refused('coupon_redeem', $detail !== '' ? $detail : $reason, $reason === 'coupon_answer_refused');

        return new LicenceActionResult(false, $reason, true, $detail);
    }

    /** A `larena.coupon-check` answer read strictly: any part out of shape makes the whole answer `coupon_check_invalid`. */
    private static function preview(string $answer, DateTimeImmutable $now): CouponPreview
    {
        $invalid = new CouponPreview(false, 'coupon_check_invalid', true);
        $data = json_decode($answer, true, 8);
        if (!is_array($data) || ($data['schema'] ?? null) !== 'larena.coupon-check' || !in_array($data['mode'] ?? null, CouponPreview::MODES, true)
            || !is_string($data['offer'] ?? null) || preg_match(self::OFFER, $data['offer']) !== 1
            || !is_string($data['confirmation'] ?? null) || preg_match(self::CONFIRMATION, $data['confirmation']) !== 1
            || !is_string($data['expires_at'] ?? null)) {
            return $invalid;
        }
        $expires = DateTimeImmutable::createFromFormat(DATE_ATOM, $data['expires_at']);
        // A token already past, or one meant to live longer than the agreed 10 minutes (with a minute for clocks).
        if ($expires === false || $expires <= $now || $expires->getTimestamp() > $now->getTimestamp() + 11 * 60) {
            return $invalid;
        }
        $ends = null;
        if (($data['ends_at'] ?? null) !== null) {
            $ends = is_string($data['ends_at']) ? DateTimeImmutable::createFromFormat(DATE_ATOM, $data['ends_at']) : false;
            if ($ends === false) {
                return $invalid;
            }
        }
        $title = is_string($data['title'] ?? null) && preg_match('/\A[^\x00-\x1f\x7f<>]{1,120}\z/u', $data['title']) === 1 ? $data['title'] : null;

        return new CouponPreview(true, 'coupon_checked', true, $data['mode'], $data['offer'], $title, $ends, $data['confirmation'], $expires);
    }

    /**
     * The server's unsigned `coupon` note, read only for the words: mode, offer and end (an invalid part is dropped).
     *
     * @return array{mode: string, offer: ?string, ends_at: ?DateTimeImmutable}
     */
    private static function note(string $answer): array
    {
        $data = json_decode($answer, true, 8);
        $note = is_array($data) && is_array($data['coupon'] ?? null) ? $data['coupon'] : [];
        $offer = is_string($note['offer'] ?? null) && preg_match(self::OFFER, $note['offer']) === 1 ? $note['offer'] : null;
        $ends = is_string($note['ends_at'] ?? null) ? DateTimeImmutable::createFromFormat(DATE_ATOM, $note['ends_at']) : false;

        return ['mode' => in_array($note['mode'] ?? null, CouponPreview::MODES, true) ? $note['mode'] : 'granted', 'offer' => $offer, 'ends_at' => $ends === false ? null : $ends];
    }
}
