<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Taste\TaxonomyAttribute;
use Illuminate\Database\Seeder;

class TaxonomyV1Seeder extends Seeder
{
    public function run(): void
    {
        /** @var list<array<string, mixed>> $attributes */
        $attributes = require database_path('seeders/taxonomy_v1.php');

        foreach ($attributes as $attribute) {
            TaxonomyAttribute::query()->updateOrCreate(
                [
                    'key' => $attribute['key'],
                    'version' => $attribute['version'],
                ],
                $attribute,
            );
        }
    }
}
