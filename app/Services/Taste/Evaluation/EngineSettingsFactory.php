<?php

declare(strict_types=1);

namespace App\Services\Taste\Evaluation;

use App\Models\Taste\EvaluationSession;
use Illuminate\Support\Str;
use TasteLab\PreferenceEngine\Config\Settings;
use TasteLab\PreferenceEngine\Feature\FeatureSpace;
use TasteLab\PreferenceEngine\Selection\AcquisitionStrategy;
use TasteLab\PreferenceEngine\Selection\CoreInformationGainAcquisition;
use TasteLab\PreferenceEngine\Selection\MarginUncertaintyAcquisition;
use TasteLab\PreferenceEngine\Selection\PredictiveVarianceAcquisition;

/**
 * Maps config('taste.evaluation') and session-snapshotted settings into preference-engine Settings.
 */
final class EngineSettingsFactory
{
    /**
     * @param  array<string, mixed>  $overrides
     */
    public function fromSession(?EvaluationSession $session = null, array $overrides = []): Settings
    {
        /** @var array<string, mixed> $configDefaults */
        $configDefaults = config('taste.evaluation', []);
        $sessionSettings = $session !== null ? ($session->settings ?? []) : [];

        $merged = array_replace_recursive(
            $configDefaults,
            $sessionSettings,
            $overrides,
        );

        return $this->fromArray($merged);
    }

    /**
     * @param  array<string, mixed>  $evalConfig
     */
    public function fromArray(array $evalConfig): Settings
    {
        $defaults = Settings::defaults()->toArray();
        /** @var array<string, mixed> $policy */
        $policy = is_array($evalConfig['policy'] ?? null) ? $evalConfig['policy'] : [];

        $mapped = [
            'priorVariance' => $this->floatOr($evalConfig, 'prior_variance', $defaults['priorVariance']),
            'nonCorePriorVariance' => $this->nullableFloatOr($evalConfig, 'non_core_prior_variance', $defaults['nonCorePriorVariance']),
            'biasPriorVariance' => $this->floatOr($evalConfig, 'bias_prior_variance', $defaults['biasPriorVariance']),
            'inheritVarianceFloor' => $this->floatOr($evalConfig, 'inherit_variance', $defaults['inheritVarianceFloor']),
            'likeWeight' => $this->floatOr($evalConfig, 'like_weight', $defaults['likeWeight']),
            'superLikeWeight' => $this->floatOr($evalConfig, 'super_like_weight', $defaults['superLikeWeight']),
            'dislikeWeight' => $this->floatOr($evalConfig, 'dislike_weight', $defaults['dislikeWeight']),
            'chipWeight' => $this->floatOr($evalConfig, 'chip_weight', $defaults['chipWeight']),
            'commentSignalWeight' => $this->floatOr($evalConfig, 'comment_weight', $defaults['commentSignalWeight']),
            'commentSignalThreshold' => $this->floatOr($evalConfig, 'comment_probability_threshold', $defaults['commentSignalThreshold']),
            'minVariance' => $this->floatOr($evalConfig, 'min_variance', $defaults['minVariance']),

            'measuredClip' => $this->floatOr($evalConfig, 'measured_clip', $defaults['measuredClip']),
            'measuredScale' => $this->floatOr($evalConfig, 'measured_scale', $defaults['measuredScale']),

            'coldStartSize' => $this->intOr($evalConfig, 'cold_start_size', $defaults['coldStartSize']),
            'coldStartMinPerOption' => $this->intOr($evalConfig, 'cold_start_min_per_style', $defaults['coldStartMinPerOption']),
            'coldStartQualityPercentile' => $this->floatOr($evalConfig, 'cold_start_top_quality_share', $defaults['coldStartQualityPercentile']),
            'coldStartStratifyAttribute' => $this->nullableStringOr($evalConfig, 'cold_start_stratify_attribute', $defaults['coldStartStratifyAttribute']),

            'roundSize' => $this->intOr($evalConfig, 'round_size', $defaults['roundSize']),
            'learnShare' => $this->floatOr($policy, 'learn', $defaults['learnShare']),
            'confirmShare' => $this->floatOr($policy, 'confirm', $defaults['confirmShare']),
            'exploreShare' => $this->floatOr($policy, 'explore', $defaults['exploreShare']),
            'candidatePoolNearest' => $this->intOr($evalConfig, 'candidate_pool_nearest', $defaults['candidatePoolNearest']),
            'candidatePoolRandom' => $this->intOr($evalConfig, 'candidate_pool_random', $defaults['candidatePoolRandom']),
            'diversityCosineMax' => $this->floatOr($evalConfig, 'round_max_cosine', $defaults['diversityCosineMax']),
            'confirmMaxGap' => $this->intOr($evalConfig, 'confirm_every', $defaults['confirmMaxGap']),
            'exploreClusterCount' => $this->intOr($evalConfig, 'explore_clusters', $defaults['exploreClusterCount']),
            'exploreClusterMaxIterations' => $this->intOr($evalConfig, 'explore_cluster_max_iterations', $defaults['exploreClusterMaxIterations']),

            'minSwipes' => $this->intOr($evalConfig, 'min_swipes', $defaults['minSwipes']),
            'maxSwipes' => $this->intOr($evalConfig, 'max_swipes', $defaults['maxSwipes']),
            'settledConfidenceThreshold' => $this->floatOr($evalConfig, 'settled_confidence', $defaults['settledConfidenceThreshold']),
            'coreSettledShareThreshold' => $this->floatOr($evalConfig, 'settled_share', $defaults['coreSettledShareThreshold']),
            'rollingAccuracyWindow' => $this->intOr($evalConfig, 'rolling_accuracy_window', $defaults['rollingAccuracyWindow']),
            'rollingAccuracyThreshold' => $this->floatOr($evalConfig, 'min_accuracy', $defaults['rollingAccuracyThreshold']),
            'neutralMeanThreshold' => $this->floatOr($evalConfig, 'neutral_mean_threshold', $defaults['neutralMeanThreshold']),
            'neutralStdThreshold' => $this->floatOr($evalConfig, 'neutral_std_threshold', $defaults['neutralStdThreshold']),
            'mixedTasteMinSwipes' => $this->intOr($evalConfig, 'mixed_taste_min_swipes', $defaults['mixedTasteMinSwipes']),
            'mixedTasteMaxAccuracy' => $this->floatOr($evalConfig, 'mixed_taste_max_accuracy', $defaults['mixedTasteMaxAccuracy']),
            'meterSettledWeight' => $this->floatOr($evalConfig, 'meter_settled_weight', $defaults['meterSettledWeight']),
            'meterAccuracyWeight' => $this->floatOr($evalConfig, 'meter_accuracy_weight', $defaults['meterAccuracyWeight']),
            'meterMaxDrop' => $this->floatOr($evalConfig, 'meter_max_drop', $defaults['meterMaxDrop']),
            'skipClusterPenaltyThreshold' => $this->intOr($evalConfig, 'skip_cluster_penalty_threshold', $defaults['skipClusterPenaltyThreshold']),
            'skipRoundMeterPenalty' => $this->floatOr($evalConfig, 'skip_round_meter_penalty', $defaults['skipRoundMeterPenalty']),

            'overrideDefaultStrength' => $this->floatOr($evalConfig, 'override_default_strength', $defaults['overrideDefaultStrength']),
            'overrideVariance' => $this->floatOr($evalConfig, 'override_variance', $defaults['overrideVariance']),
            'exportNeutralMeanThreshold' => $this->floatOr($evalConfig, 'export_neutral_mean_threshold', $defaults['exportNeutralMeanThreshold']),
            'exportConfidenceThreshold' => $this->floatOr($evalConfig, 'export_confidence_threshold', $defaults['exportConfidenceThreshold']),
            'strengthSaturation' => $this->floatOr($evalConfig, 'strength_saturation', $defaults['strengthSaturation']),
        ];

        return Settings::fromArray($mapped);
    }

    public function acquisitionStrategy(FeatureSpace $space, ?EvaluationSession $session = null): AcquisitionStrategy
    {
        /** @var array<string, mixed> $configDefaults */
        $configDefaults = config('taste.evaluation', []);
        $sessionSettings = is_array($session?->settings) ? $session->settings : [];

        $strategy = $sessionSettings['acquisition_strategy']
            ?? $configDefaults['acquisition_strategy']
            ?? 'core_information_gain';

        return match (is_string($strategy) ? strtolower(trim($strategy)) : 'core_information_gain') {
            'predictive_variance', 'predictive' => new PredictiveVarianceAcquisition,
            'margin_uncertainty', 'margin' => new MarginUncertaintyAcquisition,
            default => new CoreInformationGainAcquisition($space),
        };
    }

    /**
     * Resolve a chip label/key to its configured target groups/attributes and update direction.
     *
     * @return array{targets: list<string>, direction: string}|null
     */
    public function resolveChip(string $chip, ?EvaluationSession $session = null): ?array
    {
        $chips = $this->chipMap($session);
        $trimmed = trim($chip);

        if ($trimmed === '') {
            return null;
        }

        if (isset($chips[$trimmed])) {
            return $chips[$trimmed];
        }

        $normalized = Str::snake(strtolower($trimmed));
        $normalized = str_replace([' ', '-'], '_', $normalized);

        return $chips[$normalized] ?? null;
    }

    /**
     * @return array<string, array{targets: list<string>, direction: string}>
     */
    public function chipMap(?EvaluationSession $session = null): array
    {
        /** @var array<string, mixed> $configChips */
        $configChips = config('taste.evaluation.chips', []);
        $sessionSettings = is_array($session?->settings) ? $session->settings : [];
        /** @var array<string, mixed> $sessionChips */
        $sessionChips = is_array($sessionSettings['chips'] ?? null) ? $sessionSettings['chips'] : [];

        $merged = array_replace($configChips, $sessionChips);
        $result = [];

        foreach ($merged as $key => $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $rawTargets = $entry['targets'] ?? [];
            $targets = [];
            if (is_array($rawTargets)) {
                foreach ($rawTargets as $target) {
                    if (is_string($target) && $target !== '') {
                        $targets[] = $target;
                    }
                }
            }

            $direction = is_string($entry['direction'] ?? null) ? $entry['direction'] : 'verdict';

            $result[$key] = [
                'targets' => $targets,
                'direction' => $direction,
            ];
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $source
     */
    private function floatOr(array $source, string $key, mixed $default): float
    {
        $value = $source[$key] ?? $default;

        return is_numeric($value) ? (float) $value : (float) $default;
    }

    /**
     * @param  array<string, mixed>  $source
     */
    private function nullableFloatOr(array $source, string $key, mixed $default): ?float
    {
        if (! array_key_exists($key, $source)) {
            return is_numeric($default) ? (float) $default : null;
        }

        $value = $source[$key];

        if ($value === null || $value === '') {
            return null;
        }

        return is_numeric($value) ? (float) $value : null;
    }

    /**
     * @param  array<string, mixed>  $source
     */
    private function intOr(array $source, string $key, mixed $default): int
    {
        $value = $source[$key] ?? $default;

        return is_numeric($value) ? (int) $value : (int) $default;
    }

    /**
     * @param  array<string, mixed>  $source
     */
    private function nullableStringOr(array $source, string $key, mixed $default): ?string
    {
        if (! array_key_exists($key, $source)) {
            return is_string($default) && $default !== '' ? $default : null;
        }

        $value = $source[$key];

        return is_string($value) && $value !== '' ? $value : null;
    }
}
