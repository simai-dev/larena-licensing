<?php

declare(strict_types=1);

namespace Larena\Licensing\Site;

/**
 * Several ways to be a development copy at once: the first that names a reason wins. The site binds the partner
 * developer key ({@see DeveloperKeyAccess}) and the test addresses ({@see TestAddresses}); either gives development.
 */
final readonly class AnyDevelopmentAccess implements DevelopmentAccess
{
    /** @var list<DevelopmentAccess> */
    private array $ways;

    public function __construct(DevelopmentAccess ...$ways)
    {
        $this->ways = array_values($ways);
    }

    public function reason(string $siteHost): ?string
    {
        foreach ($this->ways as $way) {
            $reason = $way->reason($siteHost);
            if ($reason !== null) {
                return $reason;
            }
        }

        return null;
    }
}
