<?php

declare(strict_types=1);

namespace TasteLab\Curation\Services;

use App\Enums\Taste\DesignStatus;
use App\Enums\Taste\EmbeddingKind;
use App\Models\Taste\Design;
use App\Models\Taste\DesignCapture;
use App\Models\Taste\DesignEmbedding;
use TasteLab\Ai\Config\AiProfile;
use TasteLab\Ai\Decisions\DecisionsRunner;
use TasteLab\Ai\Models\AiCall;
use TasteLab\Curation\Exceptions\CurationException;
use TasteLab\Decisions\Facades\Decisions;

/**
 * Evaluates URL/embedding duplicates and Decisions quality gate to assign
 * published / review / rejected / duplicate status (SPEC §6.7).
 */
final class QualityGateService
{
    public function __construct(
        private readonly DecisionsRunner $decisions,
        private readonly SimilarityIndex $similarityIndex,
    ) {}

    public function evaluate(Design $design, ?DesignCapture $capture = null): Design
    {
        $capture ??= $design->currentCapture;
        if (! $capture instanceof DesignCapture) {
            throw new CurationException("Design [{$design->id}] has no capture for quality gate.");
        }

        // 1. Normalized URL dedupe
        $normalizedUrl = Design::normalizeUrl($design->url);
        $urlMatch = Design::query()
            ->where('id', '!=', $design->id)
            ->where('status', '!=', DesignStatus::Duplicate->value)
            ->where('url', $normalizedUrl)
            ->first();

        if ($urlMatch instanceof Design) {
            $design->forceFill([
                'status' => DesignStatus::Duplicate,
                'duplicate_of_id' => $urlMatch->id,
                'quality' => array_merge($design->quality ?? [], [
                    'dedupe_reason' => 'normalized_url',
                    'dedupe_match_id' => $urlMatch->id,
                ]),
            ])->save();

            return $design;
        }

        // 2. Image embedding cosine dedupe
        $embeddingModel = (string) config('taste.embeddings.model', 'google/gemini-embedding-2');
        $imageEmbedding = DesignEmbedding::query()
            ->where('design_id', $design->id)
            ->where('kind', EmbeddingKind::Image->value)
            ->where('model', $embeddingModel)
            ->first();

        if ($imageEmbedding instanceof DesignEmbedding) {
            $maxCosine = (float) config('taste.curation.dedupe_max_cosine', 0.97);
            $nearest = $this->similarityIndex->findNearest(
                query: $imageEmbedding->toVector(),
                model: $embeddingModel,
                excludeDesignId: $design->id,
                limit: 1,
                publishedOnly: true,
            );

            if ($nearest !== [] && $nearest[0]['similarity'] >= $maxCosine) {
                $design->forceFill([
                    'status' => DesignStatus::Duplicate,
                    'duplicate_of_id' => $nearest[0]['design_id'],
                    'quality' => array_merge($design->quality ?? [], [
                        'dedupe_reason' => 'embedding_cosine',
                        'dedupe_cosine' => round($nearest[0]['similarity'], 6),
                        'dedupe_match_id' => $nearest[0]['design_id'],
                    ]),
                ])->save();

                return $design;
            }
        }

        // 2b. Perceptual-hash dedupe (embedding-free fallback, e.g. ember-only
        // mode where embeddings are deferred): near-identical fold screenshots
        // hash within a small Hamming distance of each other.
        $ownHash = is_array($capture->measured) ? ($capture->measured['perceptual_hash'] ?? null) : null;
        if (is_string($ownHash) && $ownHash !== '') {
            $maxDistance = max(0, (int) config('taste.curation.perceptual_hash_max_distance', 6));

            $candidates = DesignCapture::query()
                ->whereHas('design', static function ($q) use ($design): void {
                    $q->where('status', DesignStatus::Published->value)
                        ->where('id', '!=', $design->id);
                })
                ->where('id', '!=', $capture->id)
                ->get(['id', 'design_id', 'measured']);

            foreach ($candidates as $candidateCapture) {
                $otherHash = is_array($candidateCapture->measured)
                    ? ($candidateCapture->measured['perceptual_hash'] ?? null)
                    : null;

                if (! is_string($otherHash) || $otherHash === '') {
                    continue;
                }

                $distance = MeasurementService::perceptualHashDistance($ownHash, $otherHash);

                if ($distance !== null && $distance <= $maxDistance) {
                    $design->forceFill([
                        'status' => DesignStatus::Duplicate,
                        'duplicate_of_id' => $candidateCapture->design_id,
                        'quality' => array_merge($design->quality ?? [], [
                            'dedupe_reason' => 'perceptual_hash',
                            'dedupe_hash_distance' => $distance,
                            'dedupe_match_id' => $candidateCapture->design_id,
                        ]),
                    ])->save();

                    return $design;
                }
            }
        }

        // 3. Decisions quality gate (Noul questions on fold screenshot)
        $foldPath = CaptureService::resolveFoldPngPath($capture);
        if ($foldPath === null || ! is_file($foldPath)) {
            throw new CurationException("Fold screenshot missing for design [{$design->id}] capture [{$capture->id}].");
        }

        // Ember-only (text-only) fallback attaches no screenshot; judge from
        // the measured facts carried in the state text instead.
        $gateState = "Website above-the-fold screenshot (1440x900) for {$design->url}. Evaluate quality gate criteria.";
        if (AiProfile::isEmberOnly()) {
            $gateState .= "\n\n".MeasurementService::factsSummary($capture);
        }

        $builder = Decisions::state($gateState)
            ->imageFromPath($foldPath)
            ->noul(
                'is_finished_site',
                'Is this a finished, professionally designed website (NOT a parked domain, template demo, error page, Cloudflare challenge, login wall, or under construction)?',
                'A complete, live, intentionally designed website.',
                'An error page, bot challenge, parked domain, login wall, template placeholder, or broken page.',
            )
            ->noul(
                'obstructed',
                'Does a cookie banner, modal popup, newsletter gate, or overlay cover a significant part of the first screen?',
                'A modal, cookie banner, or overlay blocks a major portion of the hero or content.',
                'Clean view with no major modal or only an unobtrusive footer strip.',
            )
            ->noul(
                'is_high_quality',
                'Would a professional web designer consider this site high quality?',
                'Strong typography, intentional layout, cohesive visual craft.',
                'Generic, dated, poorly aligned, broken, or low-craft execution.',
            );

        $result = $this->decisions->send(
            $builder,
            task: 'quality_gate',
            related: $design,
            scope: AiCall::SCOPE_CURATION,
        );

        $finished = $result->response->noul('is_finished_site')->probability;
        $obstructed = $result->response->noul('obstructed')->probability;
        $highQuality = $result->response->noul('is_high_quality')->probability;

        $status = $this->resolveStatus($finished, $obstructed, $highQuality);

        $design->forceFill([
            'status' => $status,
            'duplicate_of_id' => null,
            'quality' => [
                'is_finished_site' => round($finished, 4),
                'obstructed' => round($obstructed, 4),
                'is_high_quality' => round($highQuality, 4),
                'model' => $result->response->model,
                'uncalibrated' => $result->uncalibrated,
            ],
        ])->save();

        if ($status === DesignStatus::Published) {
            $this->similarityIndex->invalidate($embeddingModel);
        }

        return $design;
    }

    private function resolveStatus(float $finished, float $obstructed, float $highQuality): DesignStatus
    {
        $pubFinished = (float) config('taste.curation.quality_thresholds.is_finished_site', 0.85);
        $pubObstructedMax = (float) config('taste.curation.quality_thresholds.obstructed_max', 0.30);
        $pubHighQuality = (float) config('taste.curation.quality_thresholds.is_high_quality', 0.60);

        if ($finished >= $pubFinished && $obstructed <= $pubObstructedMax && $highQuality >= $pubHighQuality) {
            return DesignStatus::Published;
        }

        $rejFinished = (float) config('taste.curation.reject_thresholds.is_finished_site', 0.50);
        $rejObstructedMax = (float) config('taste.curation.reject_thresholds.obstructed_max', 0.70);
        $rejHighQuality = (float) config('taste.curation.reject_thresholds.is_high_quality', 0.30);

        if ($finished < $rejFinished || $obstructed > $rejObstructedMax || $highQuality < $rejHighQuality) {
            return DesignStatus::Rejected;
        }

        return DesignStatus::Review;
    }
}
