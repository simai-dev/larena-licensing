<?php

declare(strict_types=1);

namespace Larena\Licensing\Site;

use RuntimeException;

/**
 * A coupon the server refused, with its code (one of {@see SiteCoupon::SERVER_REFUSALS}); never the coupon or a key. A
 * refusal this site does not know is `coupon_refused`, or `coupon_refused_code` with the server's code as `detail`.
 */
final class CouponRefused extends RuntimeException
{
    public function __construct(string $reason, public readonly string $detail = '')
    {
        parent::__construct($reason);
    }

    /** `$code` is the server's own code when it looks like one, null when it does not (it is then never shown). */
    public static function unknown(?string $code): self
    {
        return $code === null ? new self('coupon_refused') : new self('coupon_refused_code', $code);
    }

    public function reason(): string
    {
        return $this->getMessage();
    }
}
