<?php

declare(strict_types=1);

namespace Larena\Licensing\Site;

use RuntimeException;

/**
 * The partner developer key (`ldk_…`, Specs §5.6), kept like the site key: one file outside the web root
 * (`storage/app/larena/licensing/developer-key` by default, mode 0600), written whole to a temporary file and renamed; a
 * link in its place is refused. It is never in the configuration, so a config cache or an export never holds it.
 *
 * The key is never read back to a screen, a log or a reason: {@see has()} says only whether one is kept. Failures are a
 * RuntimeException with a stable code: `developer_key_invalid`, `developer_key_unwritable`.
 */
final readonly class DeveloperKeyStore
{
    /** What Larena Server issues: `ldk_` and 48 URL-safe characters. */
    public const string FORMAT = '/\Aldk_[A-Za-z0-9_-]{48}\z/D';

    public function __construct(private string $path)
    {
    }

    public function has(): bool
    {
        return $this->read() !== null;
    }

    /** The kept key, for the requests only (never shown). */
    public function read(): ?string
    {
        if (is_link($this->path) || !is_file($this->path)) {
            return null;
        }
        $bytes = @file_get_contents($this->path, false, null, 0, 256);
        $key = is_string($bytes) ? trim($bytes) : '';

        return preg_match(self::FORMAT, $key) === 1 ? $key : null;
    }

    public static function valid(#[\SensitiveParameter] string $key): bool
    {
        return preg_match(self::FORMAT, trim($key)) === 1;
    }

    public function save(#[\SensitiveParameter] string $key): void
    {
        $key = trim($key);
        if (!self::valid($key)) {
            throw new RuntimeException('developer_key_invalid');
        }
        $directory = dirname($this->path);
        if (!is_dir($directory) && !@mkdir($directory, 0750, true) && !is_dir($directory)) {
            throw new RuntimeException('developer_key_unwritable');
        }
        if (is_link($this->path)) {
            throw new RuntimeException('developer_key_unwritable');
        }
        $temporary = $directory . '/.developer-key-' . bin2hex(random_bytes(6)) . '.tmp';
        $old = umask(0077);
        try {
            $written = @file_put_contents($temporary, $key, LOCK_EX);
        } finally {
            umask($old);
        }
        if ($written !== strlen($key)) {
            @unlink($temporary);
            throw new RuntimeException('developer_key_unwritable');
        }
        @chmod($temporary, 0600);
        if (!@rename($temporary, $this->path)) {
            @unlink($temporary);
            throw new RuntimeException('developer_key_unwritable');
        }
    }

    /** Removes the kept key (a link in its place is removed as a link, never followed). */
    public function forget(): void
    {
        if (is_link($this->path) || is_file($this->path)) {
            @unlink($this->path);
        }
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['path' => $this->path, 'key' => $this->has() ? '[set]' : null];
    }
}
