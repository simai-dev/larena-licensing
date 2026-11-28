<?php

declare(strict_types=1);

namespace Larena\Licensing\Site;

use RuntimeException;

/** A write refused before it starts ({@see SiteDataAccess::assertWrite()}): the message is the stable reason code. */
final class SiteDataReadOnly extends RuntimeException
{
    public function __construct(public readonly SiteDataDecision $decision)
    {
        parent::__construct($decision->reasonCode);
    }
}
