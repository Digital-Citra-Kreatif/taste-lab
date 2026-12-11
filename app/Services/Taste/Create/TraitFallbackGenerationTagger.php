<?php

declare(strict_types=1);

namespace App\Services\Taste\Create;

use App\Models\Taste\Generation;
use App\Services\Taste\Create\Contracts\GenerationTagger;
use App\Services\Taste\Evaluation\FeatureSpaceBuilder;
use TasteLab\PreferenceEngine\Feature\FeatureVector;

/**
 * Fallback tagger used when Decisions tagging is unavailable: builds a
 * feature vector from the direction's stated leaning traits (each = 1.0).
 */
final readonly class TraitFallbackGenerationTagger implements GenerationTagger
{
    public function __construct(
        private FeatureSpaceBuilder $featureSpaces,
    ) {}

    public function tag(Generation $generation, string $foldPngPath): ?FeatureVector
    {
        $session = $generation->profile?->session()->first();

        if ($session === null) {
            return null;
        }

        $space = $this->featureSpaces->build($session->taxonomy_version);
        $traitMap = is_array($generation->trait_map) ? $generation->trait_map : [];
        $leaning = is_array($traitMap['leaning_traits'] ?? null) ? $traitMap['leaning_traits'] : [];
        $byName = [];

        foreach ($leaning as $trait) {
            $byName[(string) $trait] = 1.0;
        }

        $parentTraits = $generation->parent?->trait_map['traits'] ?? null;

        if (! is_array($parentTraits) || $parentTraits === []) {
            $parentTraits = is_array($traitMap['traits'] ?? null) ? $traitMap['traits'] : [];
        }

        foreach (array_keys($parentTraits) as $trait) {
            $byName[(string) $trait] = $byName[(string) $trait] ?? 0.5;
        }

        return FeatureVector::fromNamed($space, $byName);
    }
}
