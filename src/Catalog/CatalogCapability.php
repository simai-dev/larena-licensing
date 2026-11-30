<?php

declare(strict_types=1);

namespace Larena\Licensing\Catalog;

/**
 * One function of the shipped capability catalog ({@see CapabilityCatalog}): its registry id, the package that
 * declares it, its tier, trial and trial length in days from the Specs registry, and how a screen shows it (area, plain words, what it
 * needs, whether it is the system itself and always on).
 *
 * A function the shipped catalog does not know yet but the server names (an addon newer than the site's release,
 * {@see CapabilityCatalog::withServerKnown()}) is `fromServer`: paid, its trial decided by the server, its words the
 * server's `title` when it gave one, else the neutral {@see UNLISTED_TITLE} / {@see UNLISTED_DESCRIPTION} naming the id
 * (`:id`, {@see replace()}).
 */
final readonly class CatalogCapability
{
    public const string TIER_FREE = 'free';

    public const string TIER_PAID = 'paid';

    /** The neutral words of a function the shipped catalog does not list (`:id` is its id), in ru and en. */
    public const string UNLISTED_TITLE = 'larena-licensing::capabilities.unlisted.title';

    public const string UNLISTED_DESCRIPTION = 'larena-licensing::capabilities.unlisted.description';

    /** @param list<string> $requires */
    public function __construct(
        public string $id,
        public string $package,
        public string $kind,
        public string $tier,
        public bool $trialEligible,
        public string $area,
        public bool $alwaysOn,
        public array $requires,
        public string $titleKey,
        public string $descriptionKey,
        public ?int $trialDays = null,
        /** The server's own title for a function the shipped catalog does not list; null otherwise. */
        public ?string $title = null,
        /** True for a function only the server names, not the shipped catalog. */
        public bool $fromServer = false,
    ) {
    }

    /**
     * A function the shipped catalog does not list, as the server names it: paid (never free without the signed
     * snapshot), the trial for the server to decide, the neutral words unless the server gave a title.
     */
    public static function fromServer(string $id, string $package = '', ?string $title = null): self
    {
        return new self($id, $package, 'server_named', self::TIER_PAID, true, '', false, [], self::UNLISTED_TITLE,
            self::UNLISTED_DESCRIPTION, null, $title, true);
    }

    /**
     * What goes into the words of `title_key` / `description_key`: the id for the neutral words, else nothing.
     *
     * @return array<string, string>
     */
    public function replace(): array
    {
        return $this->fromServer ? ['id' => $this->id] : [];
    }

    /** Free by default: the catalog says so, no snapshot needed (owner decision 2026-11-25). */
    public function isFree(): bool
    {
        return $this->tier === self::TIER_FREE;
    }

    /** @param array<string, mixed> $entry */
    public static function fromArray(array $entry): self
    {
        $requires = is_array($entry['requires'] ?? null) ? array_values(array_filter($entry['requires'], 'is_string')) : [];

        return new self(
            (string) ($entry['id'] ?? ''),
            (string) ($entry['package'] ?? ''),
            (string) ($entry['kind'] ?? ''),
            (string) ($entry['tier'] ?? ''),
            ($entry['trial_eligible'] ?? false) === true,
            (string) ($entry['area'] ?? ''),
            ($entry['always_on'] ?? false) === true,
            $requires,
            (string) ($entry['title_key'] ?? ''),
            (string) ($entry['description_key'] ?? ''),
            self::days($entry['trial_days'] ?? null),
        );
    }

    /** A trial length the catalog may carry: a whole number of days, 1 to 90; anything else is no length. */
    public static function days(mixed $value): ?int
    {
        return is_int($value) && $value >= 1 && $value <= 90 ? $value : null;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'package' => $this->package,
            'kind' => $this->kind,
            'tier' => $this->tier,
            'trial_eligible' => $this->trialEligible,
            'trial_days' => $this->trialDays,
            'area' => $this->area,
            'always_on' => $this->alwaysOn,
            'requires' => $this->requires,
            'title_key' => $this->titleKey,
            'description_key' => $this->descriptionKey,
        ];
    }
}
