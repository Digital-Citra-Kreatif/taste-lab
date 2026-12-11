<?php

declare(strict_types=1);

namespace Database\Factories\Taste;

use App\Enums\Taste\SourceKind;
use App\Models\Taste\Source;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Source>
 */
class SourceFactory extends Factory
{
    protected $model = Source::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $galleries = [
            'Godly',
            'Minimal Gallery',
            'Land-book',
            'Siteinspire',
            'Httpster',
            'Lapa Ninja',
            'One Page Love',
        ];

        $name = $this->faker->randomElement($galleries).' '.$this->faker->unique()->numerify('###');

        return [
            'name' => $name,
            'kind' => SourceKind::Gallery,
            'config' => [
                'url' => 'https://example-gallery.test/'.strtolower(str_replace(' ', '-', $name)),
                'max_pages' => 5,
                'wait_ms' => 2500,
            ],
            'active' => true,
            'last_crawled_at' => now()->subDays($this->faker->numberBetween(1, 14)),
        ];
    }

    public function own(): static
    {
        return $this->state(fn (): array => [
            'kind' => SourceKind::Own,
            'config' => [
                'seed_list' => 'own-portfolio',
            ],
        ]);
    }

    public function manual(): static
    {
        return $this->state(fn (): array => [
            'kind' => SourceKind::Manual,
            'config' => [],
        ]);
    }

    public function search(): static
    {
        return $this->state(fn (): array => [
            'kind' => SourceKind::Search,
            'config' => [
                'query' => 'award winning editorial studio website',
                'limit' => 25,
            ],
        ]);
    }

    public function inactive(): static
    {
        return $this->state(fn (): array => [
            'active' => false,
        ]);
    }
}
