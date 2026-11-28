<?php

declare(strict_types=1);

namespace Larena\Licensing\Site;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;

/**
 * Since when the site has more than its plan allows (matrix 26): for each limit of the snapshot (`limits`), the date
 * the site was first seen above it. The grace period counts from that date; the site going back within the limit
 * takes the entry off, so a later downgrade starts a new grace period.
 *
 * One JSON file in shared storage (`storage/app/larena/licensing/downgrades.json`).
 */
final readonly class PlanDowngrades
{
    private const string SCHEMA = 'larena.licensing-plan-downgrades';

    public function __construct(private string $path)
    {
    }

    /**
     * Notes what the site has against one limit now; returns since when it is above the limit, null when within.
     */
    public function observe(string $limit, int $allowed, int $used, DateTimeImmutable $now): ?DateTimeImmutable
    {
        $all = $this->all();
        if ($used <= $allowed) {
            if (isset($all[$limit])) {
                unset($all[$limit]);
                $this->write($all);
            }

            return null;
        }
        $entry = $all[$limit] ?? null;
        $since = $entry !== null ? DateTimeImmutable::createFromFormat(DATE_ATOM, $entry['since']) : false;
        if ($since === false) {
            $since = $now->setTimezone(new DateTimeZone('UTC'));
        }
        if ($entry === null || $entry['allowed'] !== $allowed || $entry['used'] !== $used) {
            $all[$limit] = ['since' => $since->format(DateTimeInterface::ATOM), 'allowed' => $allowed, 'used' => $used];
            $this->write($all);
        }

        return $since;
    }

    /** @return array<string, array{since: string, allowed: int, used: int}> */
    public function all(): array
    {
        $data = JsonFile::read($this->path, self::SCHEMA);
        $over = [];
        foreach (is_array($data['over'] ?? null) ? $data['over'] : [] as $limit => $item) {
            if (is_string($limit) && preg_match(SnapshotVerifier::CAPABILITY, $limit) === 1 && is_array($item) && is_string($item['since'] ?? null)
                && DateTimeImmutable::createFromFormat(DATE_ATOM, $item['since']) !== false && is_int($item['allowed'] ?? null) && is_int($item['used'] ?? null)) {
                $over[$limit] = ['since' => $item['since'], 'allowed' => $item['allowed'], 'used' => $item['used']];
            }
        }

        return $over;
    }

    /** @param array<string, array{since: string, allowed: int, used: int}> $all */
    private function write(array $all): void
    {
        ksort($all, SORT_STRING);
        JsonFile::write($this->path, self::SCHEMA, ['over' => $all === [] ? new \stdClass() : $all]);
    }
}
