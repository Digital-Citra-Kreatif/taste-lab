<?php

declare(strict_types=1);

namespace App\Services\Taste;

use TasteLab\PreferenceEngine\Config\Settings;
use TasteLab\PreferenceEngine\Export\ProfileExporter;
use TasteLab\PreferenceEngine\Feature\FeatureSpace;
use TasteLab\PreferenceEngine\Model\FeatureOverride;
use TasteLab\PreferenceEngine\Model\OverrideDirection;
use TasteLab\PreferenceEngine\Model\Posterior;
use TasteLab\PreferenceEngine\Model\PreferenceModel;

/**
 * Computes effective = posterior ⊕ overrides and reference pool filtering (SPEC §9.4).
 *
 * Pure and stateless so it can be unit-tested without database or network I/O
 * and reused by evaluation inheritance (SPEC §5.2) and Create (SPEC §10.1).
 */
final class EffectiveProfileService
{
    /**
     * Compute the effective posterior, exported profile data, flat effective weights,
     * and reference pool from a base posterior + stored overrides.
     *
     * @param  array<array-key, mixed>  $rawOverrides
     * @param  list<string>  $likedDesignIds
     * @param  list<string>  $pinnedDesignIds
     * @param  list<string>  $excludedDesignIds
     */
    public function compute(
        Posterior $posterior,
        FeatureSpace $space,
        ?Settings $settings = null,
        array $rawOverrides = [],
        array $likedDesignIds = [],
        array $pinnedDesignIds = [],
        array $excludedDesignIds = [],
    ): EffectiveProfileResult {
        $resolvedSettings = $settings ?? Settings::defaults();
        $overrides = $this->parseOverrides($rawOverrides, $posterior, $resolvedSettings);

        $model = new PreferenceModel($resolvedSettings);
        $effectivePosterior = $model->applyOverrides($posterior, $overrides);
        $profileData = (new ProfileExporter($resolvedSettings))->export($posterior, $space, $overrides);

        $pinned = $this->normalizeIds($pinnedDesignIds);
        $excluded = $this->normalizeIds($excludedDesignIds);

        return new EffectiveProfileResult(
            effectivePosterior: $effectivePosterior,
            profileData: $profileData,
            appliedOverrides: $overrides,
            effectiveWeights: self::weightsMap($effectivePosterior),
            referencePool: $this->filterReferencePool($likedDesignIds, $pinned, $excluded),
            pinnedDesignIds: $pinned,
            excludedDesignIds: $excluded,
        );
    }

    /**
     * Parse stored override payloads (associative by feature or list of objects)
     * into validated FeatureOverride instances restricted to features present in $posterior.
     *
     * @param  array<array-key, mixed>  $rawOverrides
     * @return list<FeatureOverride>
     */
    public function parseOverrides(
        array $rawOverrides,
        Posterior $posterior,
        ?Settings $settings = null,
    ): array {
        $resolvedSettings = $settings ?? Settings::defaults();
        /** @var array<string, FeatureOverride> $byFeature */
        $byFeature = [];

        foreach ($rawOverrides as $key => $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $feature = is_string($entry['feature'] ?? null) && $entry['feature'] !== ''
                ? $entry['feature']
                : (is_string($key) && $key !== '' ? $key : null);

            if ($feature === null || $posterior->indexOf($feature) === null) {
                continue;
            }

            $directionRaw = $entry['direction'] ?? null;
            if (! is_string($directionRaw)) {
                continue;
            }

            $direction = OverrideDirection::tryFrom(strtolower(trim($directionRaw)));
            if ($direction === null) {
                continue;
            }

            if ($direction === OverrideDirection::Neutral) {
                $byFeature[$feature] = FeatureOverride::neutral($feature);

                continue;
            }

            $rawStrength = $entry['strength'] ?? $resolvedSettings->overrideDefaultStrength;
            $strength = is_numeric($rawStrength)
                ? abs((float) $rawStrength)
                : $resolvedSettings->overrideDefaultStrength;

            $byFeature[$feature] = new FeatureOverride($feature, $direction, $strength);
        }

        return array_values($byFeature);
    }

    /**
     * Flatten a Posterior into [featureName => mean] compatible with PosteriorCodec::fromInheritedProfile().
     *
     * @return array<string, float>
     */
    public static function weightsMap(Posterior $posterior): array
    {
        $weights = [];

        foreach ($posterior->featureNames as $index => $name) {
            $weights[$name] = $posterior->means[$index];
        }

        return $weights;
    }

    /**
     * Compute Create's reference pool: (liked \ excluded) ∪ pinned (SPEC §9.4).
     * Pinned designs are placed first and forced in even if not in $likedDesignIds.
     *
     * @param  list<string>  $likedDesignIds
     * @param  list<string>  $pinnedDesignIds
     * @param  list<string>  $excludedDesignIds
     * @return list<string>
     */
    public function filterReferencePool(
        array $likedDesignIds,
        array $pinnedDesignIds = [],
        array $excludedDesignIds = [],
    ): array {
        $liked = $this->normalizeIds($likedDesignIds);
        $pinned = $this->normalizeIds($pinnedDesignIds);
        $excludedLookup = array_flip($this->normalizeIds($excludedDesignIds));

        $pool = [];
        $seen = [];

        foreach ($pinned as $id) {
            $pool[] = $id;
            $seen[$id] = true;
        }

        foreach ($liked as $id) {
            if (isset($excludedLookup[$id]) || isset($seen[$id])) {
                continue;
            }

            $pool[] = $id;
            $seen[$id] = true;
        }

        return $pool;
    }

    /**
     * @param  list<string>  $ids
     * @return list<string>
     */
    private function normalizeIds(array $ids): array
    {
        $clean = [];
        $seen = [];

        foreach ($ids as $id) {
            $trimmed = trim($id);
            if ($trimmed === '' || isset($seen[$trimmed])) {
                continue;
            }

            $clean[] = $trimmed;
            $seen[$trimmed] = true;
        }

        return $clean;
    }
}
