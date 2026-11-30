<?php

declare(strict_types=1);

namespace Larena\Licensing\Catalog;

use JsonException;
use Larena\Licensing\Site\SnapshotVerifier;
use Larena\Licensing\Site\VerifiedSnapshot;

/**
 * The capability catalog shipped with the package (`resources/catalog/capabilities.json`), generated from the Specs
 * capability registry by `composer run catalog:refresh`: sites have no Specs checkout, so the package carries what
 * the registry says. Paid or free is this data, not code (owner decision 2026-11-25).
 */
final readonly class CapabilityCatalog
{
    public const string ID_PREFIX = 'larena.capability.';

    public const string SHIPPED = __DIR__ . '/../../resources/catalog/capabilities.json';

    /**
     * @param array<string, CatalogCapability> $capabilities by id, sorted
     * @param list<string> $areas in the order screens show them
     */
    public function __construct(private array $capabilities, private array $areas = [])
    {
    }

    /** The catalog the package ships; empty when the file is missing or unreadable. */
    public static function shipped(): self
    {
        try {
            return self::fromFile(self::SHIPPED);
        } catch (\RuntimeException) {
            return new self([]);
        }
    }

    public static function fromFile(string $path): self
    {
        $bytes = is_file($path) ? file_get_contents($path) : false;
        if (!is_string($bytes)) {
            throw new \RuntimeException('capability_catalog_missing');
        }
        try {
            $document = json_decode($bytes, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new \RuntimeException('capability_catalog_malformed');
        }

        return self::fromArray(is_array($document) ? $document : []);
    }

    /** @param array<string, mixed> $document */
    public static function fromArray(array $document): self
    {
        $capabilities = [];
        foreach (is_array($document['capabilities'] ?? null) ? $document['capabilities'] : [] as $entry) {
            if (is_array($entry) && is_string($entry['id'] ?? null) && $entry['id'] !== '') {
                $capabilities[$entry['id']] = CatalogCapability::fromArray($entry);
            }
        }
        ksort($capabilities, SORT_STRING);
        $areas = is_array($document['areas'] ?? null) ? array_values(array_filter($document['areas'], 'is_string')) : [];

        return new self($capabilities, $areas);
    }

    /**
     * This catalog as the base, plus every function the server names that it does not list: the ones the signed snapshot
     * carries (`capabilities`, `trials`) and the ones the server's addon list offers (`GET <source>/addons`, kept by
     * {@see \Larena\Licensing\Site\SiteAddons}). So an addon newer than the site's release is known without a new release:
     * shown, tried and bought. What is shipped stays as shipped; an added function is paid ({@see CatalogCapability::fromServer()}),
     * so nothing becomes free this way, and what the site may run is still only the signed snapshot.
     *
     * @param list<array<string, mixed>> $offers the kept addon list (not signed: `title`, `capabilities`, `packages` read with care)
     */
    public function withServerKnown(?VerifiedSnapshot $snapshot, array $offers = []): self
    {
        /** @var array<string, array{package: string, title: ?string}> $named */
        $named = [];
        foreach ($snapshot === null ? [] : [...$snapshot->capabilities, ...array_keys($snapshot->trials)] as $id) {
            $named[$id] ??= ['package' => '', 'title' => null];
        }
        foreach ($offers as $offer) {
            $capabilities = is_array($offer['capabilities'] ?? null) ? $offer['capabilities'] : [];
            $packages = is_array($offer['packages'] ?? null) ? array_values(array_filter($offer['packages'], 'is_string')) : [];
            $title = is_string($offer['title'] ?? null) && trim($offer['title']) !== '' ? mb_substr(trim($offer['title']), 0, 120) : null;
            foreach ($capabilities as $id) {
                if (!is_string($id)) {
                    continue;
                }
                $named[$id] ??= ['package' => '', 'title' => null];
                // An offer of one function names that function; an offer of several names the set, not each.
                $named[$id]['title'] ??= count($capabilities) === 1 ? $title : null;
                $named[$id]['package'] = $named[$id]['package'] !== '' ? $named[$id]['package'] : ($packages[0] ?? '');
            }
        }
        $capabilities = $this->capabilities;
        foreach ($named as $id => $known) {
            $id = (string) $id;
            if (!isset($capabilities[$id]) && self::isId($id)) {
                $capabilities[$id] = CatalogCapability::fromServer($id, $known['package'], $known['title']);
            }
        }
        if (count($capabilities) === count($this->capabilities)) {
            return $this;
        }
        ksort($capabilities, SORT_STRING);

        return new self($capabilities, $this->areas);
    }

    /** Whether a text can be a capability id of the catalog: `larena.capability.<…>` in the registry's form. */
    public static function isId(string $id): bool
    {
        return str_starts_with($id, self::ID_PREFIX) && strlen($id) <= 200 && preg_match(SnapshotVerifier::CAPABILITY, $id) === 1;
    }

    public function get(string $id): ?CatalogCapability
    {
        return $this->capabilities[$id] ?? null;
    }

    /** @return list<CatalogCapability> sorted by id */
    public function all(): array
    {
        return array_values($this->capabilities);
    }

    /** @return list<string> */
    public function areas(): array
    {
        return $this->areas;
    }

    /** @return list<string> the capabilities free for every site */
    public function freeIds(): array
    {
        return array_values(array_map(static fn (CatalogCapability $capability): string => $capability->id,
            array_filter($this->capabilities, static fn (CatalogCapability $capability): bool => $capability->isFree())));
    }

    public function isEmpty(): bool
    {
        return $this->capabilities === [];
    }

    /**
     * Everything switching `$id` on also needs, in the order to switch them on (needed ones first), without the
     * functions that are always on. Unknown ids are left out.
     *
     * @return list<string>
     */
    public function requiredFor(string $id): array
    {
        $order = [];
        $visit = function (string $current, array $path) use (&$visit, &$order): void {
            $capability = $this->capabilities[$current] ?? null;
            if ($capability === null || isset($path[$current])) {
                return;
            }
            $path[$current] = true;
            foreach ($capability->requires as $required) {
                $visit($required, $path);
            }
            if (!$capability->alwaysOn && !in_array($current, $order, true)) {
                $order[] = $current;
            }
        };
        $visit($id, []);

        return array_values(array_filter($order, static fn (string $item): bool => $item !== $id));
    }

    /**
     * The functions that need `$id`, directly or through another: what switching it off switches off too.
     *
     * @return list<string> sorted
     */
    public function dependantsOf(string $id): array
    {
        $found = [];
        foreach ($this->capabilities as $capability) {
            if ($capability->id !== $id && in_array($id, $this->requiredFor($capability->id), true)) {
                $found[] = $capability->id;
            }
        }
        sort($found, SORT_STRING);

        return $found;
    }
}
