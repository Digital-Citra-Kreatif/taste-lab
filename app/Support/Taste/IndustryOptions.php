<?php

declare(strict_types=1);

namespace App\Support\Taste;

use App\Models\Taste\TaxonomyAttribute;

final class IndustryOptions
{
    /**
     * Return [key => label] options for the taxonomy `industry` attribute.
     * Reads the latest version from `taste_taxonomy_attributes`, falling back
     * to `database/seeders/taxonomy_v1.php` if the table is not seeded yet.
     *
     * @return array<string, string>
     */
    public static function all(): array
    {
        $fromDb = TaxonomyAttribute::query()
            ->where('key', 'industry')
            ->orderByDesc('version')
            ->value('options');

        if (is_array($fromDb) && $fromDb !== []) {
            /** @var array<string, string> $fromDb */
            return $fromDb;
        }

        $path = database_path('seeders/taxonomy_v1.php');
        if (! is_file($path)) {
            return [];
        }

        /** @var list<array<string, mixed>> $definitions */
        $definitions = require $path;

        foreach ($definitions as $attribute) {
            if (($attribute['key'] ?? null) === 'industry' && is_array($attribute['options'] ?? null)) {
                /** @var array<string, string> $options */
                $options = $attribute['options'];

                return $options;
            }
        }

        return [];
    }

    public static function currentTaxonomyVersion(): int
    {
        $max = TaxonomyAttribute::query()->max('version');

        return is_numeric($max) ? max(1, (int) $max) : 1;
    }
}
