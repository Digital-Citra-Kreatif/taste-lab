<?php

declare(strict_types=1);

namespace App\Services\Taste\Create;

use App\Enums\Taste\EmbeddingKind;
use App\Models\Taste\Design;
use App\Models\Taste\Generation;
use App\Support\Taste\EmbeddingVector;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use TasteLab\Ai\Config\AiProfile;
use TasteLab\Ai\Decisions\DecisionsRunner;
use TasteLab\Ai\Embeddings\EmbeddingsClient;
use TasteLab\Ai\Models\AiCall;
use TasteLab\Ai\Support\ImageFormatConverter;
use TasteLab\Curation\Services\CaptureService;
use TasteLab\Decisions\Facades\Decisions;
use TasteLab\Library\Services\EmbeddingMatrixService;

/**
 * Clone check (SPEC §10.3): embedding cosine vs every reference fold and
 * the library's nearest 5 (fail >= 0.92), plus a Decisions Noul/Score
 * check against the 3 nearest references (fail is_near_copy >= 0.5 or
 * layout_similarity >= 4 on the 1-5 scale).
 *
 * Every run records expected vs completed comparisons and a status of
 * passed / flagged / incomplete / failed. Missing embeddings, images,
 * an empty library index, or fallback/synthetic Decisions answers make
 * the check incomplete — never passed. Only a calibrated threshold
 * breach is flagged. All numbers are stored on the generation.
 */
final readonly class CloneCheckService
{
    public function __construct(
        private EmbeddingsClient $embeddings,
        private EmbeddingMatrixService $matrix,
        private DecisionsRunner $decisions,
    ) {}

    /**
     * @param  list<string>  $referenceIds
     * @return array<string, mixed>
     */
    public function check(Generation $generation, string $foldPath, array $referenceIds, ?Model $related = null): array
    {
        $maxCosine = (float) config('taste.create.clone_check.max_cosine', 0.92);
        $libraryNearest = (int) config('taste.create.clone_check.library_nearest', 5);
        $decisionsNearest = (int) config('taste.create.clone_check.decisions_nearest', 3);

        $embeddingModel = (string) config('taste.embeddings.model', 'google/gemini-embedding-2');
        $expectedReferenceComparisons = count($referenceIds);
        $expectedDecisionComparisons = $expectedReferenceComparisons === 0
            ? 0
            : min($decisionsNearest, $expectedReferenceComparisons);

        // Ember-only mode: embeddings are deferred (Meta has no embedding
        // model), so the clone check is skipped — reported honestly as
        // `skipped`, never passed and never an embedding error. Export stays
        // blocked until a reviewer records a decision, as with incomplete.
        if (AiProfile::isEmberOnly()) {
            return $this->skippedResult(
                expectedReferenceComparisons: $expectedReferenceComparisons,
                expectedLibraryComparisons: $libraryNearest,
                expectedDecisionComparisons: $expectedDecisionComparisons,
                embeddingModel: $embeddingModel,
            );
        }

        try {
            $result = $this->embeddings->embedImage(
                $foldPath,
                task: 'clone_check_embed',
                related: $related ?? $generation,
                projectId: $generation->project_id,
                scope: AiCall::SCOPE_CREATE,
            );
            $vector = EmbeddingVector::fromArray($result->vector)->normalized();
        } catch (\Throwable $e) {
            if (str_contains($e->getMessage(), 'deferred')) {
                return $this->skippedResult(
                    expectedReferenceComparisons: $expectedReferenceComparisons,
                    expectedLibraryComparisons: $libraryNearest,
                    expectedDecisionComparisons: $expectedDecisionComparisons,
                    embeddingModel: $embeddingModel,
                );
            }

            return $this->failedResult(
                expectedReferenceComparisons: $expectedReferenceComparisons,
                expectedLibraryComparisons: $libraryNearest,
                expectedDecisionComparisons: $expectedDecisionComparisons,
                libraryIndexSize: 0,
                embeddingModel: $embeddingModel,
                message: 'Clone check failed: the generated fold could not be embedded ('.$e->getMessage().').',
            );
        }

        $referenceScores = [];
        $missingReferenceIds = [];

        foreach ($referenceIds as $referenceId) {
            $design = Design::query()->find($referenceId);

            if ($design === null) {
                $missingReferenceIds[] = $referenceId;

                continue;
            }

            $score = $this->cosineToDesign($vector, $design, $embeddingModel);

            if ($score === null) {
                $missingReferenceIds[] = $referenceId;

                continue;
            }

            $referenceScores[] = [
                'design_id' => $referenceId,
                'site_name' => $design->site_name,
                'cosine' => round($score, 4),
            ];
        }

        usort($referenceScores, static fn (array $a, array $b): int => $b['cosine'] <=> $a['cosine']);

        [$libraryScores, $libraryIndexSize] = $this->nearestInLibrary($vector, $embeddingModel, $libraryNearest);
        $expectedLibraryComparisons = $libraryIndexSize === 0
            ? $libraryNearest
            : min($libraryNearest, $libraryIndexSize);

        $breached = false;
        $failingReferenceId = null;
        $warnings = [];

        foreach (array_merge($referenceScores, $libraryScores) as $entry) {
            if ($entry['cosine'] >= $maxCosine) {
                $breached = true;
                $failingReferenceId ??= $entry['design_id'];
                $warnings[] = sprintf(
                    'Embedding cosine %.4f with %s meets/exceeds the %.2f clone threshold.',
                    $entry['cosine'],
                    $entry['site_name'] ?? 'a library design',
                    $maxCosine,
                );
            }
        }

        $nearestForDecisions = array_slice($referenceScores, 0, $decisionsNearest);
        $decisionResults = [];
        $attemptedDecisionComparisons = 0;
        $completedDecisionComparisons = 0;
        $uncalibratedDecisionComparisons = 0;
        $missingDecisionIds = [];

        foreach ($nearestForDecisions as $entry) {
            $decision = $this->decisionsCheck($foldPath, $entry['design_id'], $generation);

            if ($decision === null) {
                $missingDecisionIds[] = $entry['design_id'];
                $warnings[] = sprintf('Decisions comparison vs %s could not be completed (missing reference image or unavailable answer).', $entry['site_name'] ?? 'a reference design');

                continue;
            }

            $attemptedDecisionComparisons++;
            $decisionResults[] = [
                'design_id' => $entry['design_id'],
                'site_name' => $entry['site_name'] ?? null,
                'cosine' => $entry['cosine'],
                ...$decision,
            ];

            $isCalibrated = $decision['source'] === 'decisions';

            if (! $isCalibrated) {
                $uncalibratedDecisionComparisons++;
                $warnings[] = sprintf(
                    'Decisions comparison vs %s used %s probabilities and does not count as a completed calibrated check.',
                    $entry['site_name'] ?? 'a reference design',
                    $decision['source'] === 'synthetic' ? 'synthetic' : 'fallback',
                );

                continue;
            }

            $completedDecisionComparisons++;

            $maxNearCopy = (float) config('taste.create.clone_check.max_is_near_copy', 0.50);
            $maxLayout = (int) config('taste.create.clone_check.max_layout_similarity', 4);

            if ($decision['is_near_copy'] >= $maxNearCopy || $decision['layout_similarity'] >= $maxLayout) {
                $breached = true;
                $failingReferenceId ??= $entry['design_id'];
                $warnings[] = sprintf(
                    'Decisions check vs %s: is_near_copy %.2f, layout_similarity %d (thresholds %.2f / %d).',
                    $entry['site_name'] ?? 'a reference design',
                    $decision['is_near_copy'],
                    $decision['layout_similarity'],
                    $maxNearCopy,
                    $maxLayout,
                );
            }
        }

        if ($missingReferenceIds !== []) {
            $warnings[] = sprintf(
                'Missing reference embeddings for %d of %d references; those comparisons are incomplete.',
                count($missingReferenceIds),
                $expectedReferenceComparisons,
            );
        }

        if ($libraryIndexSize === 0) {
            $warnings[] = 'Library embedding index is empty; library comparisons are incomplete.';
        }

        $expectedComparisons = $expectedReferenceComparisons + $expectedLibraryComparisons + $expectedDecisionComparisons;
        $completedComparisons = count($referenceScores) + count($libraryScores) + $completedDecisionComparisons;

        $incomplete = $expectedComparisons === 0
            || count($referenceScores) < $expectedReferenceComparisons
            || $libraryIndexSize === 0
            || count($libraryScores) < $expectedLibraryComparisons
            || $completedDecisionComparisons < $expectedDecisionComparisons
            || $uncalibratedDecisionComparisons > 0;

        $status = match (true) {
            $breached => 'flagged',
            $incomplete => 'incomplete',
            default => 'passed',
        };

        return [
            'passed' => $status === 'passed',
            'status' => $status,
            'failing_reference_id' => $failingReferenceId,
            'max_cosine' => $referenceScores === [] ? null : $referenceScores[0]['cosine'],
            'nearest_references' => $decisionResults !== [] ? $decisionResults : $referenceScores,
            'reference_cosines' => $referenceScores,
            'nearest_library' => $libraryScores,
            'embedding_model' => $result->model,
            'warnings' => $warnings,
            'regenerated' => false,
            'checked_at' => now()->toIso8601String(),
            'expected_comparisons' => $expectedComparisons,
            'completed_comparisons' => $completedComparisons,
            'checks' => [
                'reference_embeddings' => [
                    'expected' => $expectedReferenceComparisons,
                    'completed' => count($referenceScores),
                    'missing_design_ids' => $missingReferenceIds,
                ],
                'library_nearest' => [
                    'expected' => $expectedLibraryComparisons,
                    'completed' => count($libraryScores),
                    'index_size' => $libraryIndexSize,
                ],
                'decisions' => [
                    'expected' => $expectedDecisionComparisons,
                    'completed' => $completedDecisionComparisons,
                    'attempted' => $attemptedDecisionComparisons,
                    'uncalibrated' => $uncalibratedDecisionComparisons,
                    'missing_design_ids' => $missingDecisionIds,
                ],
            ],
        ];
    }

    /**
     * @return array{is_near_copy: float, layout_similarity: int, layout_similarity_position: float, source: string, uncalibrated: bool, fallback: bool, synthetic: bool, fallback_model: string|null}|null
     */
    public function decisionsCheck(string $generationFoldPath, string $referenceDesignId, Generation $generation): ?array
    {
        $design = Design::query()->with('currentCapture')->find($referenceDesignId);

        if ($design === null || $design->currentCapture === null) {
            return null;
        }

        $referenceFold = CaptureService::resolveFoldPngPath($design->currentCapture);

        if ($referenceFold === null || ! is_file($referenceFold)) {
            // Fall back to the stored (possibly WebP) fold converted on the fly.
            $stored = $design->currentCapture->fold_path;

            if ($stored === null || $stored === '' || ! Storage::disk((string) config('taste.storage.disk', 'taste'))->exists($stored)) {
                return null;
            }

            $referenceFold = Storage::disk((string) config('taste.storage.disk', 'taste'))->path($stored);
            $referenceFold = ImageFormatConverter::ensureSupportedInput($referenceFold);
        }

        $generationFold = is_file($generationFoldPath)
            ? ImageFormatConverter::ensureSupportedInput($generationFoldPath)
            : $generationFoldPath;

        try {
            $builder = Decisions::state('Page A is a newly generated design direction. Page B is a real reference website. Judge whether Page A copies Page B.')
                ->imageFromPath($generationFold, 'Page A: generated direction')
                ->imageFromPath($referenceFold, 'Page B: reference website')
                ->noul(
                    'is_near_copy',
                    'Page A copies page B\'s layout and visual style so closely that it would read as the same site.',
                    'Same composition, same visual hierarchy and styling; a viewer would confuse the two pages or read A as B copied.',
                    'Clearly a different layout, composition or visual treatment inspired by various sources.',
                )
                ->score('layout_similarity', 'How similar is Page A\'s layout to Page B\'s layout?', [
                    1 => 'Completely different layout.',
                    2 => 'Some shared traits but a distinctly different composition.',
                    3 => 'Moderate resemblance in structure.',
                    4 => 'Strong resemblance: same major sections in the same arrangement.',
                    5 => 'Near-identical layout to Page B.',
                ]);
        } catch (\Throwable) {
            return null;
        }

        try {
            $result = $this->decisions->send(
                $builder,
                task: 'clone_check',
                related: $generation,
                projectId: $generation->project_id,
                scope: AiCall::SCOPE_CREATE,
            );

            $noul = $result->response->noul('is_near_copy');
            $score = $result->response->score('layout_similarity');
        } catch (\Throwable) {
            return null;
        }

        $synthetic = $this->isSynthetic($result->response->annotations, $result->response->model, $result->response->provider);
        $fallback = $result->uncalibrated || $result->fallbackModel !== null || $this->isFallback($result->response->annotations);
        $source = $synthetic ? 'synthetic' : ($fallback ? 'fallback' : 'decisions');

        // laravel-decisions reindexes score levels to a zero-based
        // position (0..4 for this 1-5 question); add the scale minimum
        // back, as TaggingService does, before comparing to the 1-5
        // threshold. Position 3 is therefore level 4 ("strong
        // resemblance") and must flag at threshold 4.
        $scaleMinimum = 1;
        $layoutSimilarity = max(1, min(5, $score->nearestLevel() + $scaleMinimum));

        return [
            'is_near_copy' => round($noul->probability, 4),
            'layout_similarity' => $layoutSimilarity,
            'layout_similarity_position' => round($score->position, 4),
            'source' => $source,
            'uncalibrated' => $fallback,
            'fallback' => $fallback && ! $synthetic,
            'synthetic' => $synthetic,
            'fallback_model' => $result->fallbackModel,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function failedResult(
        int $expectedReferenceComparisons,
        int $expectedLibraryComparisons,
        int $expectedDecisionComparisons,
        int $libraryIndexSize,
        string $embeddingModel,
        string $message,
    ): array {
        return [
            'passed' => false,
            'status' => 'failed',
            'failing_reference_id' => null,
            'max_cosine' => null,
            'nearest_references' => [],
            'reference_cosines' => [],
            'nearest_library' => [],
            'embedding_model' => $embeddingModel,
            'warnings' => [$message],
            'regenerated' => false,
            'checked_at' => now()->toIso8601String(),
            'expected_comparisons' => $expectedReferenceComparisons + $expectedLibraryComparisons + $expectedDecisionComparisons,
            'completed_comparisons' => 0,
            'checks' => [
                'reference_embeddings' => [
                    'expected' => $expectedReferenceComparisons,
                    'completed' => 0,
                    'missing_design_ids' => [],
                ],
                'library_nearest' => [
                    'expected' => $expectedLibraryComparisons,
                    'completed' => 0,
                    'index_size' => $libraryIndexSize,
                ],
                'decisions' => [
                    'expected' => $expectedDecisionComparisons,
                    'completed' => 0,
                    'attempted' => 0,
                    'uncalibrated' => 0,
                    'missing_design_ids' => [],
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function skippedResult(
        int $expectedReferenceComparisons,
        int $expectedLibraryComparisons,
        int $expectedDecisionComparisons,
        string $embeddingModel,
    ): array {
        return [
            'passed' => false,
            'status' => 'skipped',
            'failing_reference_id' => null,
            'max_cosine' => null,
            'nearest_references' => [],
            'reference_cosines' => [],
            'nearest_library' => [],
            'embedding_model' => $embeddingModel,
            'warnings' => [
                'Skipped: no embeddings in Ember-only mode (Meta has no embedding model). Run taste:reembed after funding OpenRouter to enable clone checks.',
            ],
            'regenerated' => false,
            'checked_at' => now()->toIso8601String(),
            'expected_comparisons' => $expectedReferenceComparisons + $expectedLibraryComparisons + $expectedDecisionComparisons,
            'completed_comparisons' => 0,
            'checks' => [
                'reference_embeddings' => [
                    'expected' => $expectedReferenceComparisons,
                    'completed' => 0,
                    'missing_design_ids' => [],
                    'skipped' => true,
                ],
                'library_nearest' => [
                    'expected' => $expectedLibraryComparisons,
                    'completed' => 0,
                    'index_size' => 0,
                    'skipped' => true,
                ],
                'decisions' => [
                    'expected' => $expectedDecisionComparisons,
                    'completed' => 0,
                    'attempted' => 0,
                    'uncalibrated' => 0,
                    'missing_design_ids' => [],
                    'skipped' => true,
                ],
            ],
        ];
    }

    /**
     * @param  array<int|string, mixed>  $annotations
     */
    private function isSynthetic(array $annotations, string $model, ?string $provider): bool
    {
        if ($model === 'fake-decisions' || $provider === 'fake') {
            return true;
        }

        foreach ($annotations as $annotation) {
            if (is_array($annotation) && (($annotation['type'] ?? null) === 'fake_ai' || ($annotation['fake'] ?? false) === true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int|string, mixed>  $annotations
     */
    private function isFallback(array $annotations): bool
    {
        foreach ($annotations as $annotation) {
            if (is_array($annotation)
                && (($annotation['type'] ?? null) === DecisionsRunner::UNCALIBRATED_ANNOTATION_TYPE
                    || ($annotation['uncalibrated'] ?? false) === true)) {
                return true;
            }
        }

        return false;
    }

    private function cosineToDesign(EmbeddingVector $vector, Design $design, string $embeddingModel): ?float
    {
        $embedding = $design->embeddings()
            ->where('kind', EmbeddingKind::Image->value)
            ->where('model', $embeddingModel)
            ->first();

        if ($embedding === null) {
            return null;
        }

        $other = $embedding->toVector();

        if ($other->dims() !== $vector->dims() || $other->norm() === 0.0) {
            return null;
        }

        return $vector->cosine($other->normalized());
    }

    /**
     * @return array{0: list<array{design_id: string, site_name: string|null, cosine: float}>, 1: int}
     */
    private function nearestInLibrary(EmbeddingVector $vector, string $embeddingModel, int $limit): array
    {
        $matrix = $this->matrix->matrixForModel($embeddingModel);
        $scores = [];

        foreach ($matrix as $designId => $candidate) {
            if ($candidate->dims() !== $vector->dims()) {
                continue;
            }

            $scores[$designId] = $vector->cosine($candidate);
        }

        $indexSize = count($scores);

        if ($scores === []) {
            return [[], $indexSize];
        }

        arsort($scores, SORT_NUMERIC);
        $top = array_slice($scores, 0, $limit, true);

        $names = Design::query()->whereIn('id', array_keys($top))->pluck('site_name', 'id');

        $results = [];

        foreach ($top as $designId => $similarity) {
            $results[] = [
                'design_id' => $designId,
                'site_name' => $names->get($designId),
                'cosine' => round($similarity, 4),
            ];
        }

        return [$results, $indexSize];
    }
}
