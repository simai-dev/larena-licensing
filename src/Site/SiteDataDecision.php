<?php

declare(strict_types=1);

namespace Larena\Licensing\Site;

use DateTimeImmutable;
use DateTimeInterface;

/**
 * One answer of {@see SiteDataAccess}: may this be done with the function's data now, why, and how the data stands:
 *
 * - `edit`: the data may be changed;
 * - `grace`: the plan went down and the site has more than it allows, but the grace period runs: everything works,
 *   the admin warns «через N дней сверх лимита — только чтение»;
 * - `read_only`: reading and export only (a removed addon, a function the licence does not hold, above the limit
 *   after the grace period).
 */
final readonly class SiteDataDecision
{
    public const string EDIT = 'edit';
    public const string GRACE = 'grace';
    public const string READ_ONLY = 'read_only';

    public function __construct(
        public string $capability,
        public bool $allowed,
        public string $reasonCode,
        public string $mode,
        public ?string $limit = null,
        public ?int $allowedCount = null,
        public ?int $used = null,
        public ?DateTimeImmutable $graceUntil = null,
        public ?int $daysLeft = null,
    ) {
    }

    /** @return array{capability: string, decision: string, reason_code: string, mode: string, limit: ?string, allowed: ?int, used: ?int, grace_until: ?string, days_left: ?int} */
    public function toArray(): array
    {
        return [
            'capability' => $this->capability,
            'decision' => $this->allowed ? 'allowed' : 'denied',
            'reason_code' => $this->reasonCode,
            'mode' => $this->mode,
            'limit' => $this->limit,
            'allowed' => $this->allowedCount,
            'used' => $this->used,
            'grace_until' => $this->graceUntil?->format(DateTimeInterface::ATOM),
            'days_left' => $this->daysLeft,
        ];
    }
}
