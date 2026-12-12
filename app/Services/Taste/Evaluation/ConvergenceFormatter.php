<?php

declare(strict_types=1);

namespace App\Services\Taste\Evaluation;

use TasteLab\PreferenceEngine\Convergence\AttributeAssessment;
use TasteLab\PreferenceEngine\Convergence\ConvergenceReport;
use TasteLab\PreferenceEngine\Convergence\StopReason;

/**
 * Serializes preference-engine ConvergenceReport into the session JSON structure.
 */
final class ConvergenceFormatter
{
    /**
     * @return array<string, mixed>
     */
    public static function toArray(ConvergenceReport $report, ?StopReason $stopReason = null): array
    {
        return [
            'converged' => $report->converged,
            'capped' => $report->capped,
            'stop_reason' => ($stopReason ?? $report->stopReason)?->value,
            'mixed_taste' => $report->mixedTaste,
            'meter' => $report->meter,
            'confidence' => $report->meter,
            'raw_meter' => $report->rawMeter,
            'estimated_remaining' => $report->estimatedRemainingSwipes,
            'total_swipes' => $report->totalSwipes,
            'non_skip_swipes' => $report->nonSkipSwipes,
            'core_settled_count' => $report->coreSettledCount,
            'core_total_count' => $report->coreTotalCount,
            'core_settled_share' => $report->coreSettledShare,
            'settled_share' => $report->coreSettledShare,
            'rolling_accuracy' => $report->rollingAccuracy,
            'low_informativeness_rounds' => $report->lowInformativenessRounds,
            'attributes' => array_map(
                static fn (AttributeAssessment $attr): array => [
                    'key' => $attr->attributeKey,
                    'kind' => $attr->kind->value,
                    'core' => $attr->core,
                    'confidence' => $attr->confidence,
                    'status' => $attr->status->value,
                    'top_option' => $attr->topOption,
                    'mean' => $attr->mean,
                    'std' => $attr->std,
                ],
                $report->attributes,
            ),
        ];
    }
}
