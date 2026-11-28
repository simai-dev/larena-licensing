<?php

declare(strict_types=1);

namespace Larena\Licensing\Site;

use JsonException;

/**
 * One small JSON file the site keeps outside the web root (`storage/app/larena/licensing/…`): read with its schema
 * name checked, written whole to a temporary file next to it and renamed, so a reader never sees half a file. A link
 * in its place is never read or written.
 */
final class JsonFile
{
    private const int MAX_BYTES = 262144;

    /** @return array<string, mixed>|null the data when the file is there and names the schema */
    public static function read(string $path, string $schema): ?array
    {
        if (is_link($path) || !is_file($path)) {
            return null;
        }
        $bytes = @file_get_contents($path, false, null, 0, self::MAX_BYTES);
        try {
            $data = is_string($bytes) ? json_decode($bytes, true, 16, JSON_THROW_ON_ERROR) : null;
        } catch (JsonException) {
            return null;
        }

        return is_array($data) && ($data['schema'] ?? null) === $schema ? $data : null;
    }

    /** @param array<string, mixed> $data written with `schema` first; false when it could not be written */
    public static function write(string $path, string $schema, array $data): bool
    {
        $directory = dirname($path);
        if ((!is_dir($directory) && !@mkdir($directory, 0750, true) && !is_dir($directory)) || is_link($path)) {
            return false;
        }
        $json = json_encode(['schema' => $schema, 'schema_version' => 1] + $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        $temporary = $directory . '/.' . basename($path) . '-' . bin2hex(random_bytes(6)) . '.tmp';
        if ($json === false || @file_put_contents($temporary, $json, LOCK_EX) !== strlen($json)) {
            @unlink($temporary);

            return false;
        }
        @chmod($temporary, 0640);
        if (!@rename($temporary, $path)) {
            @unlink($temporary);

            return false;
        }

        return true;
    }
}
