<?php

declare(strict_types=1);

namespace Database\Factories\Taste;

use App\Enums\Taste\AttributeSource;
use App\Models\Taste\Design;
use App\Models\Taste\DesignAttribute;
use App\Models\Taste\DesignCapture;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DesignAttribute>
 */
class DesignAttributeFactory extends Factory
{
    protected $model = DesignAttribute::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'design_id' => Design::factory(),
            'capture_id' => DesignCapture::factory(),
            'attribute_key' => 'visual_style',
            'taxonomy_version' => 1,
            'source' => AttributeSource::Ai,
            'distribution' => [
                'minimal' => 0.72,
                'editorial' => 0.18,
                'luxury' => 0.10,
            ],
            'value' => 'minimal',
            'confidence' => 0.72,
            'model' => 'typesafe/jev-1.14',
        ];
    }

    public function manual(): static
    {
        return $this->state(fn (): array => [
            'source' => AttributeSource::Manual,
            'confidence' => 1.0,
            'model' => null,
        ]);
    }

    public function measured(string $key = 'm_palette_size', string $value = '4'): static
    {
        return $this->state(fn (): array => [
            'attribute_key' => $key,
            'source' => AttributeSource::Measured,
            'distribution' => null,
            'value' => $value,
            'confidence' => 1.0,
            'model' => null,
        ]);
    }
}
