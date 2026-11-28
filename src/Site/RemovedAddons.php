<?php

declare(strict_types=1);

namespace Larena\Licensing\Site;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;

/**
 * «Дополнение удалено — данные сохранены» (matrix 20): what the site keeps after an addon's code left the running
 * release. Removing an addon takes its package out of the code only; its tables, records and files stay, and this
 * file says so: which package, which of its functions, which version left and when. While a package is listed here
 * and not installed again, {@see SiteDataAccess} answers its functions read-only; installing it again (same or newer
 * version) takes it off the list and brings editing back on the same data.
 *
 * One JSON file in shared storage (`storage/app/larena/licensing/removed-addons.json`), so every release sees it.
 */
final readonly class RemovedAddons
{
    private const string SCHEMA = 'larena.licensing-removed-addons';
    private const string PACKAGE = '/\A[a-z0-9][a-z0-9_.-]{0,99}\/[a-z0-9][a-z0-9_.-]{0,99}\z/D';

    public function __construct(private string $path)
    {
    }

    /**
     * Notes that a package's code was removed and its data kept. Marking it again keeps the first date.
     *
     * @param list<string> $capabilities the package's functions
     */
    public function mark(string $package, array $capabilities, ?string $version, DateTimeImmutable $at): bool
    {
        if (preg_match(self::PACKAGE, $package) !== 1) {
            return false;
        }
        $all = $this->all();
        $all[$package] = [
            'package' => $package,
            'capabilities' => array_values(array_unique(array_filter($capabilities, static fn (string $id): bool => preg_match(SnapshotVerifier::CAPABILITY, $id) === 1))),
            'version' => $version !== null && preg_match('/\A[A-Za-z0-9][A-Za-z0-9._+-]{0,63}\z/D', $version) === 1 ? $version : null,
            'removed_at' => $all[$package]['removed_at'] ?? $at->setTimezone(new DateTimeZone('UTC'))->format(DateTimeInterface::ATOM),
            'data' => 'kept',
        ];

        return $this->write($all);
    }

    /** Takes a package off the list (installed again); true when it was listed. */
    public function clear(string $package): bool
    {
        $all = $this->all();
        if (!isset($all[$package])) {
            return false;
        }
        unset($all[$package]);

        return $this->write($all);
    }

    /** @return array<string, array{package: string, capabilities: list<string>, version: ?string, removed_at: string, data: string}> */
    public function all(): array
    {
        $data = JsonFile::read($this->path, self::SCHEMA);
        $addons = [];
        foreach (is_array($data['addons'] ?? null) ? $data['addons'] : [] as $item) {
            if (!is_array($item) || !is_string($item['package'] ?? null) || preg_match(self::PACKAGE, $item['package']) !== 1
                || !is_array($item['capabilities'] ?? null) || !is_string($item['removed_at'] ?? null)
                || DateTimeImmutable::createFromFormat(DATE_ATOM, $item['removed_at']) === false) {
                continue;
            }
            $addons[$item['package']] = [
                'package' => $item['package'],
                'capabilities' => array_values(array_filter($item['capabilities'], static fn (mixed $id): bool => is_string($id) && preg_match(SnapshotVerifier::CAPABILITY, $id) === 1)),
                'version' => is_string($item['version'] ?? null) ? $item['version'] : null,
                'removed_at' => $item['removed_at'],
                'data' => 'kept',
            ];
        }
        ksort($addons, SORT_STRING);

        return $addons;
    }

    /** The removed package a function belongs to; null when none lists it. */
    public function forCapability(string $capability): ?array
    {
        foreach ($this->all() as $addon) {
            if (in_array($capability, $addon['capabilities'], true)) {
                return $addon;
            }
        }

        return null;
    }

    /** @param array<string, array<string, mixed>> $all */
    private function write(array $all): bool
    {
        ksort($all, SORT_STRING);

        return JsonFile::write($this->path, self::SCHEMA, ['addons' => array_values($all)]);
    }
}
