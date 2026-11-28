<?php

declare(strict_types=1);

namespace Larena\Licensing\Site;

use DateTimeImmutable;
use DateTimeInterface;

/**
 * A `larena.developer-access` schema_version 1 whose signature verified with a trusted entitlement key: who the partner
 * developer is, which closed packages the key lets the site take (`*` for all), its state and how long it holds. It
 * never carries the developer key.
 */
final readonly class VerifiedDeveloperAccess
{
    /** @param list<string> $packages vendor/name, or `*` */
    public function __construct(
        public string $keyId,
        public string $developerId,
        public string $client,
        public string $product,
        public array $packages,
        public string $state,
        public DateTimeImmutable $issuedAt,
        public DateTimeImmutable $validUntil,
    ) {
    }

    /** Whether the access lists the package (or `*`). */
    public function covers(string $package): bool
    {
        return in_array('*', $this->packages, true) || in_array($package, $this->packages, true);
    }

    /** @return array{developer_id: string, client: string, packages: list<string>, issued_at: string, valid_until: string} */
    public function toArray(): array
    {
        return [
            'developer_id' => $this->developerId,
            'client' => $this->client,
            'packages' => $this->packages,
            'issued_at' => $this->issuedAt->format(DateTimeInterface::ATOM),
            'valid_until' => $this->validUntil->format(DateTimeInterface::ATOM),
        ];
    }
}
