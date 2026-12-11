<?php

declare(strict_types=1);

namespace App\Services\Taste;

use TasteLab\PreferenceEngine\Export\ProfileData;
use TasteLab\PreferenceEngine\Model\FeatureOverride;
use TasteLab\PreferenceEngine\Model\Posterior;

/**
 * Pure value object holding the computed effective posterior, export,
 * flat effective weights map, and filtered reference pool (SPEC §9.4).
 */
final readonly class EffectiveProfileResult
{
    /**
     * @param  list<FeatureOverride>  $appliedOverrides
     * @param  array<string, float>  $effectiveWeights
     * @param  list<string>  $referencePool
     * @param  list<string>  $pinnedDesignIds
     * @param  list<string>  $excludedDesignIds
     */
    public function __construct(
        public Posterior $effectivePosterior,
        public ProfileData $profileData,
        public array $appliedOverrides,
        public array $effectiveWeights,
        public array $referencePool,
        public array $pinnedDesignIds,
        public array $excludedDesignIds,
    ) {}
}
