<?php

declare(strict_types=1);

namespace Database\Factories\Taste;

use App\Enums\Taste\EmbeddingKind;
use App\Models\Taste\Design;
use App\Models\Taste\DesignCapture;
use App\Models\Taste\DesignEmbedding;
use App\Support\Taste\EmbeddingVector;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DesignEmbedding>
 */
class DesignEmbeddingFactory extends Factory
{
    protected $model = DesignEmbedding::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $dims = 16;
        $values = [];

        for ($i = 0; $i < $dims; $i++) {
            $values[] = $this->faker->randomFloat(4, -1.0, 1.0);
        }

        $vector = EmbeddingVector::fromArray($values)->normalized();

        return [
            'design_id' => Design::factory(),
            'capture_id' => DesignCapture::factory(),
            'kind' => EmbeddingKind::Image,
            'model' => 'google/gemini-embedding-2',
            'dims' => $vector->dims(),
            'vector' => $vector->toBinary(),
        ];
    }

    public function text(): static
    {
        return $this->state(fn (): array => [
            'kind' => EmbeddingKind::Text,
        ]);
    }
}
