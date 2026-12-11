<?php

declare(strict_types=1);

namespace Database\Factories\Taste;

use App\Enums\Taste\AttributeKind;
use App\Enums\Taste\AttributeSource;
use App\Enums\Taste\DesignStatus;
use App\Enums\Taste\EmbeddingKind;
use App\Enums\Taste\SourceKind;
use App\Models\Taste\Design;
use App\Models\Taste\DesignAttribute;
use App\Models\Taste\DesignCapture;
use App\Models\Taste\DesignEmbedding;
use App\Models\Taste\Source;
use App\Support\Taste\EmbeddingVector;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Design>
 */
class DesignFactory extends Factory
{
    protected $model = Design::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $slug = $this->faker->unique()->slug(2);
        $industries = [
            'saas_devtools',
            'ai_data',
            'fintech_finance',
            'ecommerce_retail',
            'fashion_beauty',
            'food_hospitality',
            'architecture_real_estate',
            'agency_studio',
            'portfolio_personal',
            'media_publishing',
            'culture_arts',
        ];

        $headlines = [
            'Editorial serif split-screen layout on warm off-white paper with crisp hairline rules.',
            'Dark high-contrast bento grid pairing geometric sans headlines with monospace metadata.',
            'Full-bleed architectural photography hero with minimal top navigation and generous margins.',
            'Asymmetric Swiss-grid showcase using oversized index numerals and sharp zero-radius framing.',
            'Calm monochrome single-column narrative with restrained type scale and subtle grain texture.',
        ];

        $headline = $this->faker->randomElement($headlines);

        return [
            'url' => "https://{$slug}.example.test",
            'site_name' => ucwords(str_replace('-', ' ', $slug)),
            'source_id' => Source::factory(),
            'source_kind' => SourceKind::Gallery,
            'status' => DesignStatus::Published,
            'duplicate_of_id' => null,
            'current_capture_id' => null,
            'headline_summary' => $headline,
            'description' => $headline.' Above the fold, a compact horizontal header links four sections over an uncrowded canvas. Display typography dominates the left column while a framed visual anchor balances the right side with restrained colour contrast and minimal decorative chrome.',
            'quality' => [
                'is_finished_site' => 0.96,
                'obstructed' => 0.04,
                'is_high_quality' => 0.87,
            ],
            'industry' => $this->faker->randomElement($industries),
            'notes' => null,
        ];
    }

    public function pending(): static
    {
        return $this->state(fn (): array => [
            'status' => DesignStatus::Pending,
            'description' => null,
            'headline_summary' => null,
            'quality' => null,
        ]);
    }

    public function processing(): static
    {
        return $this->state(fn (): array => [
            'status' => DesignStatus::Processing,
        ]);
    }

    public function inReview(): static
    {
        return $this->state(fn (): array => [
            'status' => DesignStatus::Review,
            'quality' => [
                'is_finished_site' => 0.89,
                'obstructed' => 0.42,
                'is_high_quality' => 0.64,
            ],
        ]);
    }

    public function rejected(): static
    {
        return $this->state(fn (): array => [
            'status' => DesignStatus::Rejected,
            'quality' => [
                'is_finished_site' => 0.40,
                'obstructed' => 0.75,
                'is_high_quality' => 0.20,
            ],
        ]);
    }

    public function duplicateOf(Design $original): static
    {
        return $this->state(fn (): array => [
            'status' => DesignStatus::Duplicate,
            'duplicate_of_id' => $original->id,
        ]);
    }

    /**
     * Populates a capture, realistic attribute probability distributions, and
     * packed float32 embeddings so UI/evaluation factories have full design rows.
     */
    public function withCaptureAndAttributes(int $embeddingDims = 16): static
    {
        return $this->afterCreating(function (Design $design) use ($embeddingDims): void {
            $capture = DesignCapture::factory()->for($design)->create();
            $design->forceFill(['current_capture_id' => $capture->id])->saveQuietly();

            /** @var list<array<string, mixed>> $definitions */
            $definitions = require database_path('seeders/taxonomy_v1.php');

            foreach ($definitions as $definition) {
                /** @var string $key */
                $key = $definition['key'];
                /** @var string $kind */
                $kind = $definition['kind'];

                if ($kind === AttributeKind::Measured->value) {
                    $measured = $capture->measured ?? [];
                    $raw = $measured[$key] ?? 1.0;

                    DesignAttribute::query()->create([
                        'design_id' => $design->id,
                        'capture_id' => $capture->id,
                        'attribute_key' => $key,
                        'taxonomy_version' => 1,
                        'source' => AttributeSource::Measured,
                        'distribution' => null,
                        'value' => is_scalar($raw) ? (string) $raw : '0',
                        'confidence' => 1.0,
                        'model' => null,
                    ]);

                    continue;
                }

                if ($kind === AttributeKind::Choice->value) {
                    /** @var array<string, string> $options */
                    $options = $definition['options'] ?? [];
                    $optionKeys = array_keys($options);
                    $chosen = $key === 'industry' && $design->industry !== null && in_array($design->industry, $optionKeys, true)
                        ? $design->industry
                        : $this->faker->randomElement($optionKeys);

                    $remaining = 0.22;
                    $otherCount = max(1, count($optionKeys) - 1);
                    $distribution = [];

                    foreach ($optionKeys as $optionKey) {
                        $distribution[$optionKey] = $optionKey === $chosen
                            ? 0.78
                            : round($remaining / $otherCount, 4);
                    }

                    DesignAttribute::query()->create([
                        'design_id' => $design->id,
                        'capture_id' => $capture->id,
                        'attribute_key' => $key,
                        'taxonomy_version' => 1,
                        'source' => AttributeSource::Ai,
                        'distribution' => $distribution,
                        'value' => (string) $chosen,
                        'confidence' => 0.78,
                        'model' => 'typesafe/jev-1.14',
                    ]);

                    continue;
                }

                if ($kind === AttributeKind::Score->value) {
                    $peak = $this->faker->numberBetween(1, 5);
                    $weights = [];
                    $sum = 0.0;

                    for ($level = 1; $level <= 5; $level++) {
                        $weight = $level === $peak ? 0.62 : (abs($level - $peak) === 1 ? 0.16 : 0.03);
                        $weights[(string) $level] = $weight;
                        $sum += $weight;
                    }

                    $distribution = [];
                    $expected = 0.0;

                    foreach ($weights as $level => $weight) {
                        $prob = round($weight / $sum, 4);
                        $distribution[$level] = $prob;
                        $expected += ((int) $level) * $prob;
                    }

                    DesignAttribute::query()->create([
                        'design_id' => $design->id,
                        'capture_id' => $capture->id,
                        'attribute_key' => $key,
                        'taxonomy_version' => 1,
                        'source' => AttributeSource::Ai,
                        'distribution' => $distribution,
                        'value' => number_format($expected, 2, '.', ''),
                        'confidence' => (float) $distribution[(string) $peak],
                        'model' => 'typesafe/jev-1.14',
                    ]);

                    continue;
                }

                $probYes = $this->faker->randomFloat(2, 0.05, 0.95);

                DesignAttribute::query()->create([
                    'design_id' => $design->id,
                    'capture_id' => $capture->id,
                    'attribute_key' => $key,
                    'taxonomy_version' => 1,
                    'source' => AttributeSource::Ai,
                    'distribution' => [
                        'yes' => $probYes,
                        'no' => round(1.0 - $probYes, 2),
                    ],
                    'value' => number_format($probYes, 2, '.', ''),
                    'confidence' => max($probYes, 1.0 - $probYes),
                    'model' => 'typesafe/jev-1.14',
                ]);
            }

            foreach ([EmbeddingKind::Image, EmbeddingKind::Text] as $kind) {
                $components = [];

                for ($i = 0; $i < $embeddingDims; $i++) {
                    $components[] = $this->faker->randomFloat(4, -1.0, 1.0);
                }

                $vector = EmbeddingVector::fromArray($components)->normalized();

                DesignEmbedding::query()->create([
                    'design_id' => $design->id,
                    'capture_id' => $capture->id,
                    'kind' => $kind,
                    'model' => 'google/gemini-embedding-2',
                    'dims' => $vector->dims(),
                    'vector' => $vector->toBinary(),
                ]);
            }
        });
    }
}
