<?php

declare(strict_types=1);

namespace Larena\Licensing\Site;

/**
 * The developer key's state with its reason code and, when one is kept and verifies, the access itself (also when it
 * has expired, so the admin can say until when it ran). Never the key.
 */
final readonly class DeveloperAccessStatus
{
    public function __construct(
        public DeveloperAccessState $state,
        public string $reasonCode,
        public ?VerifiedDeveloperAccess $access = null,
    ) {
    }

    public function active(): bool
    {
        return $this->state === DeveloperAccessState::Active;
    }

    /**
     * @return array{state: string, reason_code: string, developer_id: ?string, client: ?string, packages: list<string>,
     *     issued_at: ?string, valid_until: ?string}
     */
    public function toArray(): array
    {
        $access = $this->access?->toArray();

        return [
            'state' => $this->state->value,
            'reason_code' => $this->reasonCode,
            'developer_id' => $access['developer_id'] ?? null,
            'client' => $access['client'] ?? null,
            'packages' => $access['packages'] ?? [],
            'issued_at' => $access['issued_at'] ?? null,
            'valid_until' => $access['valid_until'] ?? null,
        ];
    }
}
