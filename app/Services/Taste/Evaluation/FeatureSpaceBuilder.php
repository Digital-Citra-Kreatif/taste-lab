<?php

declare(strict_types=1);

namespace App\Services\Taste\Evaluation;

use App\Enums\Taste\AttributeKind;
use App\Models\Taste\TaxonomyAttribute;
use RuntimeException;
use TasteLab\PreferenceEngine\Feature\AttributeDefinition;
use TasteLab\PreferenceEngine\Feature\FeatureSpace;

/**
 * Builds a preference-engine FeatureSpace from taste_taxonomy_attributes for a given taxonomy version.
 */
final readonly class FeatureSpaceBuilder
{
    public function __construct(
        private LibraryStatsRepository $stats,
    ) {}

    public function hasModelAttributes(int $taxonomyVersion): bool
    {
        return TaxonomyAttribute::query()
            ->forVersion($taxonomyVersion)
            ->inPreferenceModel()
            ->exists();
    }

    public function build(int $taxonomyVersion): FeatureSpace
    {
        $attributes = TaxonomyAttribute::query()
            ->forVersion($taxonomyVersion)
            ->ordered()
            ->get();

        if ($attributes->isEmpty() || ! $attributes->contains('in_preference_model', true)) {
            throw new RuntimeException("No in-model taxonomy attributes found for taxonomy version [{$taxonomyVersion}].");
        }

        $measuredStats = $this->stats->measuredStats($taxonomyVersion);
        $definitions = [];

        foreach ($attributes as $attribute) {
            $definitions[] = $this->toAttributeDefinition($attribute, $measuredStats);
        }

        return new FeatureSpace($definitions);
    }

    /**
     * @param  array<string, array{mean: float, std: float}>  $measuredStats
     */
    private function toAttributeDefinition(TaxonomyAttribute $attribute, array $measuredStats): AttributeDefinition
    {
        return match ($attribute->kind) {
            AttributeKind::Choice => AttributeDefinition::choice(
                key: $attribute->key,
                group: $attribute->group,
                options: $this->extractOptionKeys($attribute->options ?? []),
                core: $attribute->core,
                inModel: $attribute->in_preference_model,
            ),
            AttributeKind::Score => AttributeDefinition::score(
                key: $attribute->key,
                group: $attribute->group,
                core: $attribute->core,
                scaleMin: $this->scaleBound($attribute->scale, 'min', 1.0),
                scaleMax: $this->scaleBound($attribute->scale, 'max', 5.0),
                inModel: $attribute->in_preference_model,
            ),
            AttributeKind::Tag => AttributeDefinition::tag(
                key: $attribute->key,
                group: $attribute->group,
                core: $attribute->core,
                inModel: $attribute->in_preference_model,
            ),
            AttributeKind::Measured => AttributeDefinition::measured(
                key: $attribute->key,
                group: $attribute->group,
                mean: $measuredStats[$attribute->key]['mean'] ?? 0.0,
                std: $measuredStats[$attribute->key]['std'] ?? 1.0,
                core: $attribute->core,
                inModel: $attribute->in_preference_model,
            ),
        };
    }

    /**
     * @param  array<array-key, mixed>  $options
     * @return list<string>
     */
    private function extractOptionKeys(array $options): array
    {
        if (array_is_list($options)) {
            return array_map(
                static fn (mixed $v): string => is_scalar($v) ? (string) $v : '',
                $options,
            );
        }

        return array_map(
            static fn (int|string $k): string => (string) $k,
            array_keys($options),
        );
    }

    /**
     * @param  array<string, mixed>|null  $scale
     */
    private function scaleBound(?array $scale, string $key, float $default): float
    {
        if ($scale === null || ! isset($scale[$key]) || ! is_numeric($scale[$key])) {
            return $default;
        }

        return (float) $scale[$key];
    }
}
