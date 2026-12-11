<?php

declare(strict_types=1);

namespace App\Services\Taste\Profile;

use App\Models\Taste\EvaluationSession;
use App\Models\Taste\Project;
use App\Services\Taste\EffectiveProfileResult;
use Laravel\Ai\Files\Image as AiImage;
use TasteLab\PreferenceEngine\Export\ProfileData;

/**
 * Assembled deterministic input passed to the Profile Writer AI tier (SPEC §9.1).
 */
final readonly class ProfileWriterInput
{
    /**
     * @param  array<string, mixed>  $exporterPayload
     * @param  list<array<string, mixed>>  $topLikedDesigns
     * @param  list<array<string, mixed>>  $topDislikedDesigns
     * @param  list<AiImage>  $images
     * @param  array{overall: array<string, int>, by_verdict: array<string, array<string, int>>}  $chipsCounts
     * @param  list<array<string, mixed>>  $comments
     * @param  list<array<string, mixed>>  $mixedTasteClusters
     * @param  array<string, string>  $sessionVerdictByDesignId
     */
    public function __construct(
        public EvaluationSession $session,
        public Project $project,
        public EffectiveProfileResult $effectiveProfile,
        public ProfileData $profileData,
        public array $exporterPayload,
        public array $topLikedDesigns,
        public array $topDislikedDesigns,
        public array $images,
        public array $chipsCounts,
        public array $comments,
        public bool $mixedTaste,
        public array $mixedTasteClusters,
        public array $sessionVerdictByDesignId,
    ) {}
}
