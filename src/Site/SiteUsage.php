<?php

declare(strict_types=1);

namespace Larena\Licensing\Site;

use Closure;
use InvalidArgumentException;
use Throwable;

/**
 * How much the site has of what a plan may limit (matrix 26): each package counts its own (records, sites, users)
 * and registers the counter under a limit id, the same id the snapshot's `limits` uses (`storage.records`). Licensing
 * never counts anything itself. A counter that fails answers null: nothing is refused on a count it could not make.
 */
final class SiteUsage
{
    /** @var array<string, Closure(): int> */
    private array $counters = [];

    /** @param Closure(): int $count */
    public function register(string $limit, Closure $count): void
    {
        if (preg_match(SnapshotVerifier::CAPABILITY, $limit) !== 1) {
            throw new InvalidArgumentException('licensing_limit_id_invalid');
        }
        $this->counters[$limit] = $count;
    }

    /** @return list<string> the limits some package counts */
    public function limits(): array
    {
        $limits = array_keys($this->counters);
        sort($limits, SORT_STRING);

        return $limits;
    }

    public function count(string $limit): ?int
    {
        $counter = $this->counters[$limit] ?? null;
        if ($counter === null) {
            return null;
        }
        try {
            $used = $counter();
        } catch (Throwable) {
            return null;
        }

        return $used >= 0 ? $used : null;
    }
}
