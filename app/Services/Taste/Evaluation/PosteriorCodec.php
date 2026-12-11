<?php

declare(strict_types=1);

namespace App\Services\Taste\Evaluation;

use TasteLab\PreferenceEngine\Config\Settings;
use TasteLab\PreferenceEngine\Feature\FeatureSpace;
use TasteLab\PreferenceEngine\Model\Posterior;

/**
 * Encodes/decodes Posterior payloads and adapts profile effective_weights or legacy factory shapes.
 */
final class PosteriorCodec
{
    /**
     * Decode a stored posterior array and align it to the target FeatureSpace.
     *
     * @param  array<string, mixed>|null  $data
     */
    public static function decode(?array $data, FeatureSpace $space, Settings $settings): Posterior
    {
        if ($data === null || $data === []) {
            return Posterior::initial($space, $settings);
        }

        if (isset($data['feature_space_hash'], $data['feature_names'], $data['means'], $data['variances'])) {
            return Posterior::fromArray($data)->alignTo($space, $settings);
        }

        // Fallback for factory/legacy shape: ['mean' => [...], 'variance' => [...]]
        $meanMap = is_array($data['mean'] ?? null) ? $data['mean'] : (is_array($data['means'] ?? null) ? $data['means'] : []);
        $varMap = is_array($data['variance'] ?? null) ? $data['variance'] : (is_array($data['variances'] ?? null) ? $data['variances'] : []);

        $initial = Posterior::initial($space, $settings);
        $means = $initial->means;
        $variances = $initial->variances;

        foreach ($space->features() as $feature) {
            $name = $feature->name;
            $lookup = $name;

            if ($feature->isBias && ! array_key_exists($name, $meanMap) && array_key_exists('bias', $meanMap)) {
                $lookup = 'bias';
            }

            if (array_key_exists($lookup, $meanMap) && is_numeric($meanMap[$lookup])) {
                $means[$feature->index] = (float) $meanMap[$lookup];
            }

            if (array_key_exists($lookup, $varMap) && is_numeric($varMap[$lookup]) && (float) $varMap[$lookup] > 0.0) {
                $variances[$feature->index] = (float) $varMap[$lookup];
            }
        }

        return new Posterior(array_values($means), array_values($variances), $initial->featureNames, $space->hash());
    }

    /**
     * Build an inherited posterior from a prior project's profile effective_weights
     * (and optional export.effective_posterior variances), with variance floored at inheritVarianceFloor.
     * Returns null when effective_weights is empty so callers can fall back to blank.
     *
     * @param  array<string, mixed>|null  $effectiveWeights
     * @param  array<string, mixed>|null  $export
     */
    public static function fromInheritedProfile(
        ?array $effectiveWeights,
        ?array $export,
        FeatureSpace $space,
        Settings $settings,
    ): ?Posterior {
        if ($effectiveWeights === null || $effectiveWeights === []) {
            return null;
        }

        // Case 1: effective_weights stores a full serialized Posterior array.
        if (isset($effectiveWeights['feature_space_hash'], $effectiveWeights['feature_names'], $effectiveWeights['means'], $effectiveWeights['variances'])) {
            return Posterior::fromArray($effectiveWeights)
                ->alignTo($space, $settings)
                ->inherit($settings);
        }

        // Case 2: ['mean' => [...], 'variance' => [...]] or ['means' => [...], 'variances' => [...]]
        if (isset($effectiveWeights['mean']) || isset($effectiveWeights['means'])) {
            return self::decode($effectiveWeights, $space, $settings)->inherit($settings);
        }

        // Case 3: flat associative map [featureName => floatWeight]
        $exportedPosterior = null;
        if (is_array($export) && is_array($export['effective_posterior'] ?? null)) {
            $rawPost = $export['effective_posterior'];
            if (isset($rawPost['feature_space_hash'], $rawPost['feature_names'], $rawPost['means'], $rawPost['variances'])) {
                $exportedPosterior = Posterior::fromArray($rawPost)->alignTo($space, $settings);
            }
        }

        $initial = Posterior::initial($space, $settings);
        $means = $initial->means;
        $variances = $initial->variances;
        $matchedAny = false;

        foreach ($space->features() as $feature) {
            $name = $feature->name;
            $lookup = $name;

            if ($feature->isBias && ! array_key_exists($name, $effectiveWeights) && array_key_exists('bias', $effectiveWeights)) {
                $lookup = 'bias';
            }

            if (array_key_exists($lookup, $effectiveWeights) && is_numeric($effectiveWeights[$lookup])) {
                $means[$feature->index] = (float) $effectiveWeights[$lookup];
                $prevVar = $exportedPosterior !== null ? $exportedPosterior->varianceOf($name) : 0.0;
                $variances[$feature->index] = max($prevVar, $settings->inheritVarianceFloor);
                $matchedAny = true;
            } elseif ($exportedPosterior !== null) {
                $variances[$feature->index] = max($exportedPosterior->varianceOf($name), $settings->inheritVarianceFloor);
            }
        }

        if (! $matchedAny) {
            return null;
        }

        return new Posterior(array_values($means), array_values($variances), $initial->featureNames, $space->hash());
    }
}
