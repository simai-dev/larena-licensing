<?php

declare(strict_types=1);

namespace Larena\Licensing\Site;

use RuntimeException;

/**
 * A developer access that is not taken, or a refusal the update server named for a developer key, with a stable
 * reason code as the message. The message never carries the key, the access bytes or the signature.
 */
final class DeveloperAccessRefused extends RuntimeException
{
    public function reason(): string
    {
        return $this->getMessage();
    }
}
