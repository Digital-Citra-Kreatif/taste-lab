<?php

declare(strict_types=1);

namespace App\Casts\Taste;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * Stores JSON payloads gzip-compressed in a BLOB column (SPEC §8.4, §12).
 *
 * @implements CastsAttributes<array<array-key, mixed>|null, array<array-key, mixed>|null>
 */
final class CompressedJsonCast implements CastsAttributes
{
    /**
     * @param  array<string, mixed>  $attributes
     * @return array<array-key, mixed>|null
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?array
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (! is_string($value)) {
            throw new InvalidArgumentException("Compressed JSON attribute [{$key}] must be read as a string.");
        }

        $json = str_starts_with($value, "\x1f\x8b")
            ? gzdecode($value)
            : $value;

        if ($json === false) {
            throw new InvalidArgumentException("Failed to decompress JSON attribute [{$key}].");
        }

        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        if (! is_array($decoded)) {
            throw new InvalidArgumentException("Decoded compressed JSON attribute [{$key}] must be an array.");
        }

        return $decoded;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        $encoded = json_encode($value, JSON_THROW_ON_ERROR);
        $compressed = gzencode($encoded, 6);

        if ($compressed === false) {
            throw new InvalidArgumentException("Failed to compress JSON attribute [{$key}].");
        }

        return $compressed;
    }
}
