<?php

declare(strict_types=1);

namespace App\Services\Taste;

use App\Enums\Taste\SessionStartMode;
use App\Enums\Taste\SessionStatus;
use App\Enums\Taste\SwipeVerdict;
use App\Exceptions\Taste\InvalidLifecycleTransitionException;
use App\Jobs\Taste\ParseSwipeCommentJob;
use App\Models\Taste\Design;
use App\Models\Taste\EvaluationSession;
use App\Models\Taste\Swipe;
use App\Models\Taste\TaxonomyAttribute;
use App\Models\User;
use App\Services\Taste\Contracts\SessionInitializer;
use App\Services\Taste\Evaluation\ConvergenceFormatter;
use App\Services\Taste\Evaluation\DesignItemLoader;
use App\Services\Taste\Evaluation\EngineSettingsFactory;
use App\Services\Taste\Evaluation\FeatureSpaceBuilder;
use App\Services\Taste\Evaluation\LibraryStatsRepository;
use App\Services\Taste\Evaluation\PosteriorCodec;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use TasteLab\PreferenceEngine\Config\Settings;
use TasteLab\PreferenceEngine\Contracts\Item;
use TasteLab\PreferenceEngine\Convergence\Convergence;
use TasteLab\PreferenceEngine\Convergence\ConvergenceReport;
use TasteLab\PreferenceEngine\Convergence\SwipeRecord;
use TasteLab\PreferenceEngine\Export\ProfileExporter;
use TasteLab\PreferenceEngine\Feature\FeatureSpace;
use TasteLab\PreferenceEngine\Feature\FeatureVector;
use TasteLab\PreferenceEngine\Model\Posterior;
use TasteLab\PreferenceEngine\Model\PreferenceModel;
use TasteLab\PreferenceEngine\Model\SwipeObservation;
use TasteLab\PreferenceEngine\Model\Verdict;
use TasteLab\PreferenceEngine\Selection\SelectionPolicy;
use TasteLab\PreferenceEngine\Selection\Selector;
use TasteLab\PreferenceEngine\Support\Math;

/**
 * Orchestrates active evaluation sessions: card delivery, swipe recording,
 * undo, round building, convergence assessment, summary export, and replay.
 */
final readonly class EvaluateService
{
    public function __construct(
        private EvaluationSessionService $sessionService,
        private SessionInitializer $initializer,
        private EngineSettingsFactory $settingsFactory,
        private FeatureSpaceBuilder $featureSpaces,
        private LibraryStatsRepository $stats,
        private DesignItemLoader $loader,
    ) {}

    /**
     * Fetch the current card, prefetch queue, confidence meter, and round state.
     *
     * @return array<string, mixed>
     */
    public function next(EvaluationSession $session): array
    {
        return DB::transaction(function () use ($session): array {
            $lockedSession = EvaluationSession::query()
                ->whereKey($session->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedSession->status === SessionStatus::Archived) {
                throw new InvalidLifecycleTransitionException('Cannot fetch next card for an archived session.');
            }

            $space = $this->featureSpaces->build($lockedSession->taxonomy_version);
            $settings = $this->settingsFactory->fromSession($lockedSession);

            if ($lockedSession->posterior === null || $lockedSession->posterior === []) {
                $this->initializer->initialize($lockedSession);
                $lockedSession->save();
            }

            $posterior = PosteriorCodec::decode($lockedSession->posterior, $space, $settings);

            /** @var list<string> $swipedIds */
            $swipedIds = Swipe::query()
                ->where('session_id', $lockedSession->id)
                ->notUndone()
                ->whereNotNull('design_id')
                ->pluck('design_id')
                ->all();

            $queue = is_array($lockedSession->round_queue) ? $lockedSession->round_queue : [];
            $remainingIds = array_values(array_diff($queue, $swipedIds));

            if ($remainingIds === [] && $lockedSession->status === SessionStatus::Running) {
                if ($swipedIds !== [] || $queue !== []) {
                    $lockedSession->round++;
                }

                if ($swipedIds !== []) {
                    $activeSwipes = Swipe::query()
                        ->where('session_id', $lockedSession->id)
                        ->notUndone()
                        ->orderBy('round')
                        ->orderBy('position')
                        ->orderBy('id')
                        ->get();
                    $prior = $this->resolveInitialPosterior($lockedSession, $activeSwipes, $space, $settings);
                    $posterior = $this->refitPosteriorFromSwipes($lockedSession, $prior, $activeSwipes, $space, $settings, $posterior);
                    $lockedSession->posterior = $posterior->toArray();
                }

                $remainingIds = $this->buildRoundIds($lockedSession, $posterior, $space, $settings, $swipedIds);
                $lockedSession->round_queue = $remainingIds;
                $lockedSession->save();
            }

            $prefetchCount = max(0, (int) config('taste.selection.prefetch_count', 3));
            $idsToLoad = array_slice($remainingIds, 0, 1 + $prefetchCount);

            $designsById = $idsToLoad !== []
                ? Design::query()
                    ->whereIn('id', $idsToLoad)
                    ->with('currentCapture')
                    ->get()
                    ->keyBy('id')
                : collect();

            $hideSource = (bool) config('taste.selection.hide_source_while_swiping', true);
            $currentId = $remainingIds[0] ?? null;
            $currentDesign = $currentId !== null ? $designsById->get($currentId) : null;
            $currentCard = $currentDesign instanceof Design ? $this->formatCard($currentDesign, $hideSource) : null;

            $prefetchCards = [];
            foreach (array_slice($remainingIds, 1, $prefetchCount) as $prefetchId) {
                $design = $designsById->get($prefetchId);
                if ($design instanceof Design) {
                    $prefetchCards[] = $this->formatCard($design, $hideSource);
                }
            }

            $swipedInRound = Swipe::query()
                ->where('session_id', $lockedSession->id)
                ->notUndone()
                ->inRound($lockedSession->round)
                ->count();

            $convergence = is_array($lockedSession->convergence) ? $lockedSession->convergence : [];
            $meter = isset($convergence['meter']) && is_numeric($convergence['meter'])
                ? (float) $convergence['meter']
                : 0.0;
            $estimatedRemaining = isset($convergence['estimated_remaining']) && is_numeric($convergence['estimated_remaining'])
                ? (int) $convergence['estimated_remaining']
                : $settings->minSwipes;

            return [
                'session_id' => $lockedSession->id,
                'status' => $lockedSession->status->value,
                'round' => $lockedSession->round,
                'position' => $swipedInRound,
                'round_size' => count($lockedSession->round_queue ?? []),
                'remaining_in_round' => count($remainingIds),
                'current' => $currentCard,
                'prefetch' => $prefetchCards,
                'confidence' => $meter,
                'confidence_pct' => (int) round($meter * 100),
                'estimated_remaining' => $estimatedRemaining,
                'convergence' => $convergence,
                'exhausted' => $lockedSession->status === SessionStatus::Running && $currentCard === null,
            ];
        });
    }

    /**
     * Record a swipe verdict (idempotent per active session_id + design_id), update the posterior,
     * apply chip updates, assess convergence, advance/conclude as needed, and queue comment parsing.
     *
     * @param  list<string>  $chips
     * @param  list<string>  $nextRoundFocus
     * @return array{
     *     swipe: Swipe,
     *     session: EvaluationSession,
     *     convergence: array<string, mixed>,
     *     concluded: bool,
     *     round_completed: bool,
     *     idempotent: bool
     * }
     */
    public function recordSwipe(
        EvaluationSession $session,
        string|Design $design,
        SwipeVerdict $verdict,
        array $chips = [],
        ?string $comment = null,
        ?int $dwellMs = null,
        bool $expanded = false,
        bool $viewedMobile = false,
        ?User $actor = null,
        array $nextRoundFocus = [],
    ): array {
        return DB::transaction(function () use (
            $session,
            $design,
            $verdict,
            $chips,
            $comment,
            $dwellMs,
            $expanded,
            $viewedMobile,
            $actor,
            $nextRoundFocus,
        ): array {
            $lockedSession = EvaluationSession::query()
                ->whereKey($session->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $designModel = $design instanceof Design
                ? $design
                : Design::query()->findOrFail($design);

            // Idempotency key (session_id:design_id) on active non-undone swipes (SPEC §7.2).
            $existing = Swipe::query()
                ->where('session_id', $lockedSession->id)
                ->where('design_id', $designModel->id)
                ->notUndone()
                ->first();

            if ($existing !== null) {
                return [
                    'swipe' => $existing,
                    'session' => $lockedSession,
                    'convergence' => is_array($lockedSession->convergence) ? $lockedSession->convergence : [],
                    'concluded' => $lockedSession->status === SessionStatus::Concluded,
                    'round_completed' => false,
                    'idempotent' => true,
                ];
            }

            if ($lockedSession->status !== SessionStatus::Running) {
                throw new InvalidLifecycleTransitionException(sprintf(
                    'Cannot record a swipe on a session in status [%s].',
                    $lockedSession->status->value,
                ));
            }

            $space = $this->featureSpaces->build($lockedSession->taxonomy_version);
            $settings = $this->settingsFactory->fromSession($lockedSession);

            if ($lockedSession->posterior === null || $lockedSession->posterior === []) {
                $lockedSession->posterior = Posterior::initial($space, $settings)->toArray();
                $lockedSession->feature_space_hash = $space->hash();
            }

            $posteriorBefore = PosteriorCodec::decode($lockedSession->posterior, $space, $settings);
            $item = $this->loader->loadOne($designModel, $space, $settings, $lockedSession->taxonomy_version);

            $model = new PreferenceModel($settings);
            $prediction = $model->predict($posteriorBefore, $item->features());
            $engineVerdict = self::toEngineVerdict($verdict);

            $posterior = $model->update($posteriorBefore, $item->features(), $engineVerdict);

            $cleanChips = $this->normalizeChips($chips);
            if ($verdict !== SwipeVerdict::Skip && $cleanChips !== []) {
                $posterior = $this->applyChipUpdates(
                    $model,
                    $posterior,
                    $item->features(),
                    $space,
                    $engineVerdict,
                    $cleanChips,
                    $lockedSession,
                    $settings,
                );
            }

            $position = Swipe::query()
                ->where('session_id', $lockedSession->id)
                ->notUndone()
                ->inRound($lockedSession->round)
                ->count();

            $cleanComment = $this->normalizeComment($comment);

            $swipe = Swipe::query()->create([
                'session_id' => $lockedSession->id,
                'design_id' => $designModel->id,
                'round' => $lockedSession->round,
                'position' => $position,
                'verdict' => $verdict,
                'chips' => $cleanChips !== [] ? $cleanChips : null,
                'comment' => $cleanComment,
                'dwell_ms' => $dwellMs,
                'expanded' => $expanded,
                'viewed_mobile' => $viewedMobile,
                'predicted_p' => $prediction->probability,
                'posterior_before' => $posteriorBefore->toArray(),
            ]);

            $activeSwipes = Swipe::query()
                ->where('session_id', $lockedSession->id)
                ->notUndone()
                ->orderBy('round')
                ->orderBy('position')
                ->orderBy('id')
                ->get();

            $previousMeter = isset($lockedSession->convergence['meter']) && is_numeric($lockedSession->convergence['meter'])
                ? (float) $lockedSession->convergence['meter']
                : null;

            /** @var list<string> $activeDesignIds */
            $activeDesignIds = $activeSwipes->pluck('design_id')->filter()->values()->all();
            $queue = is_array($lockedSession->round_queue) ? $lockedSession->round_queue : [];
            $remainingInRound = array_values(array_diff($queue, $activeDesignIds));
            $roundCompleted = $queue !== [] && $remainingInRound === [];

            $flags = is_array($lockedSession->flags) ? $lockedSession->flags : [];
            $reopenedAtSwipes = isset($flags['reopened_at_swipes']) && is_numeric($flags['reopened_at_swipes'])
                ? (int) $flags['reopened_at_swipes']
                : null;

            $prior = $this->resolveInitialPosterior($lockedSession, $activeSwipes, $space, $settings);

            if ($roundCompleted) {
                $posterior = $this->refitPosteriorFromSwipes($lockedSession, $prior, $activeSwipes, $space, $settings, $posterior);
            }

            $report = $this->assessConvergence($posterior, $space, $settings, $activeSwipes, $previousMeter);

            $shouldConclude = $reopenedAtSwipes !== null
                ? ($roundCompleted && $report->shouldConclude())
                : $report->shouldConclude();

            if ($shouldConclude && ! $roundCompleted) {
                $posterior = $this->refitPosteriorFromSwipes($lockedSession, $prior, $activeSwipes, $space, $settings, $posterior);
                $report = $this->assessConvergence($posterior, $space, $settings, $activeSwipes, $previousMeter);
            }

            $lockedSession->feature_space_hash = $space->hash();
            $lockedSession->posterior = $posterior->toArray();
            $lockedSession->convergence = ConvergenceFormatter::toArray($report);

            $flags['mixed_taste'] = $report->mixedTaste;
            $lockedSession->flags = $flags;

            $concluded = false;

            if ($shouldConclude) {
                if ($reopenedAtSwipes !== null) {
                    unset($flags['reopened_at_swipes']);
                    $lockedSession->flags = $flags;
                }

                $lockedSession->save();
                $lockedSession = $this->sessionService->conclude($lockedSession, $actor);
                $concluded = true;
            } else {
                if ($roundCompleted) {
                    $lockedSession->round++;
                    $lockedSession->round_queue = $this->buildRoundIds(
                        $lockedSession,
                        $posterior,
                        $space,
                        $settings,
                        $activeDesignIds,
                        $nextRoundFocus,
                    );
                }

                $lockedSession->save();
            }

            if ($cleanComment !== null) {
                $swipeId = $swipe->id;
                $projectId = $lockedSession->project_id;
                DB::afterCommit(static function () use ($swipeId, $projectId): void {
                    ParseSwipeCommentJob::dispatch($swipeId, $projectId);
                });
            }

            return [
                'swipe' => $swipe,
                'session' => $lockedSession,
                'convergence' => is_array($lockedSession->convergence) ? $lockedSession->convergence : [],
                'concluded' => $concluded,
                'round_completed' => $roundCompleted,
                'idempotent' => false,
            ];
        });
    }

    /**
     * Undo the most recent active swipe, restoring posterior_before, round state, and convergence.
     *
     * @return array{
     *     undone_swipe: Swipe,
     *     session: EvaluationSession,
     *     convergence: array<string, mixed>
     * }
     */
    public function undoLast(EvaluationSession $session, ?User $actor = null): array
    {
        return DB::transaction(function () use ($session, $actor): array {
            $lockedSession = EvaluationSession::query()
                ->whereKey($session->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedSession->status === SessionStatus::Archived) {
                throw new InvalidLifecycleTransitionException('Cannot undo a swipe on an archived session.');
            }

            $lastSwipe = Swipe::query()
                ->where('session_id', $lockedSession->id)
                ->notUndone()
                ->orderByDesc('round')
                ->orderByDesc('position')
                ->orderByDesc('id')
                ->first();

            if ($lastSwipe === null) {
                throw new InvalidLifecycleTransitionException('No active swipe to undo.');
            }

            if ($lockedSession->status === SessionStatus::Concluded) {
                $lockedSession = $this->sessionService->reopen($lockedSession, $actor);
                $lockedSession = EvaluationSession::query()
                    ->whereKey($lockedSession->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();
            }

            $lastSwipe->undone_at = now();
            $lastSwipe->save();

            $space = $this->featureSpaces->build($lockedSession->taxonomy_version);
            $settings = $this->settingsFactory->fromSession($lockedSession);

            $restoredPosterior = PosteriorCodec::decode($lastSwipe->posterior_before, $space, $settings);

            if ($lastSwipe->round < $lockedSession->round) {
                $lockedSession->round = $lastSwipe->round;
                $lockedSession->round_queue = $lastSwipe->design_id !== null ? [$lastSwipe->design_id] : [];
            } elseif ($lastSwipe->design_id !== null) {
                $queue = is_array($lockedSession->round_queue) ? $lockedSession->round_queue : [];
                if (! in_array($lastSwipe->design_id, $queue, true)) {
                    array_unshift($queue, $lastSwipe->design_id);
                    $lockedSession->round_queue = $queue;
                }
            }

            $remainingSwipes = Swipe::query()
                ->where('session_id', $lockedSession->id)
                ->notUndone()
                ->orderBy('round')
                ->orderBy('position')
                ->orderBy('id')
                ->get();

            $report = $this->assessConvergenceFresh($restoredPosterior, $space, $settings, $remainingSwipes);

            $lockedSession->feature_space_hash = $space->hash();
            $lockedSession->posterior = $restoredPosterior->toArray();
            $lockedSession->convergence = ConvergenceFormatter::toArray($report);

            $flags = is_array($lockedSession->flags) ? $lockedSession->flags : [];
            $flags['mixed_taste'] = $report->mixedTaste;
            $lockedSession->flags = $flags;
            $lockedSession->save();

            return [
                'undone_swipe' => $lastSwipe,
                'session' => $lockedSession,
                'convergence' => $lockedSession->convergence,
            ];
        });
    }

    /**
     * User ends evaluation early (allowed once minimum swipe count is reached).
     */
    public function finish(EvaluationSession $session, ?User $actor = null): EvaluationSession
    {
        return DB::transaction(function () use ($session, $actor): EvaluationSession {
            $lockedSession = EvaluationSession::query()
                ->whereKey($session->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedSession->status === SessionStatus::Archived) {
                throw new InvalidLifecycleTransitionException('Cannot finish an archived session.');
            }

            if ($lockedSession->status === SessionStatus::Concluded) {
                return $lockedSession;
            }

            $settings = $this->settingsFactory->fromSession($lockedSession);
            $activeSwipes = Swipe::query()
                ->where('session_id', $lockedSession->id)
                ->notUndone()
                ->orderBy('round')
                ->orderBy('position')
                ->orderBy('id')
                ->get();

            $nonSkipCount = $activeSwipes
                ->filter(static fn (Swipe $swipe): bool => $swipe->verdict !== SwipeVerdict::Skip)
                ->count();

            if ($nonSkipCount < $settings->minSwipes) {
                throw new InvalidLifecycleTransitionException(sprintf(
                    'Cannot finish early before reaching %d non-skip swipes (%d recorded).',
                    $settings->minSwipes,
                    $nonSkipCount,
                ));
            }

            if ($this->featureSpaces->hasModelAttributes($lockedSession->taxonomy_version) && $activeSwipes->isNotEmpty()) {
                $space = $this->featureSpaces->build($lockedSession->taxonomy_version);

                return $this->refitAndConclude($lockedSession, $space, $settings, $activeSwipes, $actor);
            }

            return $this->sessionService->conclude($lockedSession, $actor);
        });
    }

    /**
     * Refit the session posterior over all active swipes, persist convergence, and conclude the session.
     *
     * @param  Collection<int, Swipe>|null  $activeSwipes
     */
    public function refitAndConclude(
        EvaluationSession $session,
        ?FeatureSpace $space = null,
        ?Settings $settings = null,
        ?Collection $activeSwipes = null,
        ?User $actor = null,
    ): EvaluationSession {
        return DB::transaction(function () use ($session, $space, $settings, $activeSwipes, $actor): EvaluationSession {
            $lockedSession = EvaluationSession::query()
                ->whereKey($session->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedSession->status === SessionStatus::Archived) {
                throw new InvalidLifecycleTransitionException('Cannot conclude an archived session.');
            }

            if ($lockedSession->status === SessionStatus::Concluded) {
                return $lockedSession;
            }

            if ($this->featureSpaces->hasModelAttributes($lockedSession->taxonomy_version)) {
                $resolvedSpace = $space ?? $this->featureSpaces->build($lockedSession->taxonomy_version);
                $resolvedSettings = $settings ?? $this->settingsFactory->fromSession($lockedSession);
                $swipes = $activeSwipes ?? Swipe::query()
                    ->where('session_id', $lockedSession->id)
                    ->notUndone()
                    ->orderBy('round')
                    ->orderBy('position')
                    ->orderBy('id')
                    ->get();

                if ($swipes->isNotEmpty()) {
                    $initialGuess = PosteriorCodec::decode($lockedSession->posterior, $resolvedSpace, $resolvedSettings);
                    $prior = $this->resolveInitialPosterior($lockedSession, $swipes, $resolvedSpace, $resolvedSettings);
                    $refitted = $this->refitPosteriorFromSwipes(
                        $lockedSession,
                        $prior,
                        $swipes,
                        $resolvedSpace,
                        $resolvedSettings,
                        $initialGuess,
                    );

                    $previousMeter = isset($lockedSession->convergence['meter']) && is_numeric($lockedSession->convergence['meter'])
                        ? (float) $lockedSession->convergence['meter']
                        : null;
                    $report = $this->assessConvergence($refitted, $resolvedSpace, $resolvedSettings, $swipes, $previousMeter);

                    $lockedSession->feature_space_hash = $resolvedSpace->hash();
                    $lockedSession->posterior = $refitted->toArray();
                    $lockedSession->convergence = ConvergenceFormatter::toArray($report);

                    $flags = is_array($lockedSession->flags) ? $lockedSession->flags : [];
                    $flags['mixed_taste'] = $report->mixedTaste;
                    $lockedSession->flags = $flags;
                    $lockedSession->save();
                }
            }

            return $this->sessionService->conclude($lockedSession, $actor);
        });
    }

    /**
     * Reopen a concluded session ("Keep going") and ensure a fresh round is queued.
     *
     * @param  list<string>  $focus
     */
    public function keepGoing(EvaluationSession $session, ?User $actor = null, array $focus = []): EvaluationSession
    {
        $reopened = $this->sessionService->reopen($session, $actor);

        return DB::transaction(function () use ($reopened, $focus): EvaluationSession {
            $locked = EvaluationSession::query()
                ->whereKey($reopened->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $flags = is_array($locked->flags) ? $locked->flags : [];
            $flags['reopened_at_swipes'] = Swipe::query()
                ->where('session_id', $locked->id)
                ->notUndone()
                ->count();
            $locked->flags = $flags;

            /** @var list<string> $swipedIds */
            $swipedIds = Swipe::query()
                ->where('session_id', $locked->id)
                ->notUndone()
                ->whereNotNull('design_id')
                ->pluck('design_id')
                ->all();

            $space = $this->featureSpaces->build($locked->taxonomy_version);
            $settings = $this->settingsFactory->fromSession($locked);
            $posterior = PosteriorCodec::decode($locked->posterior, $space, $settings);

            $locked->round++;
            $locked->round_queue = $this->buildRoundIds($locked, $posterior, $space, $settings, $swipedIds, $focus);

            $locked->save();

            return $locked;
        });
    }

    /**
     * Build and persist the next round of design IDs (optionally targeted on $focus groups/attributes).
     *
     * @param  list<string>  $focus
     * @return list<string>
     */
    public function buildNextRound(EvaluationSession $session, array $focus = []): array
    {
        return DB::transaction(function () use ($session, $focus): array {
            $locked = EvaluationSession::query()
                ->whereKey($session->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $space = $this->featureSpaces->build($locked->taxonomy_version);
            $settings = $this->settingsFactory->fromSession($locked);
            $posterior = PosteriorCodec::decode($locked->posterior, $space, $settings);

            /** @var list<string> $swipedIds */
            $swipedIds = Swipe::query()
                ->where('session_id', $locked->id)
                ->notUndone()
                ->whereNotNull('design_id')
                ->pluck('design_id')
                ->all();

            $ids = $this->buildRoundIds($locked, $posterior, $space, $settings, $swipedIds, $focus);
            $locked->round_queue = $ids;
            $locked->save();

            return $ids;
        });
    }

    /**
     * Round-break interstitial summary (top settled likes, unclear attributes/groups) from ProfileExporter.
     *
     * @return array<string, mixed>
     */
    public function summary(EvaluationSession $session): array
    {
        $space = $this->featureSpaces->build($session->taxonomy_version);
        $settings = $this->settingsFactory->fromSession($session);
        $posterior = PosteriorCodec::decode($session->posterior, $space, $settings);

        $exported = (new ProfileExporter($settings))->export($posterior, $space);

        /** @var Collection<string, TaxonomyAttribute> $taxonomyByKey */
        $taxonomyByKey = TaxonomyAttribute::query()
            ->forVersion($session->taxonomy_version)
            ->get()
            ->keyBy('key');

        $likes = [];
        foreach (array_slice($exported->likes, 0, 5) as $trait) {
            $attr = $taxonomyByKey->get($trait->attribute);
            $valueLabel = $attr?->options[$trait->value] ?? $trait->value;

            $likes[] = [
                'attribute' => $trait->attribute,
                'label' => $attr->label ?? $trait->attribute,
                'group' => $attr?->group,
                'value' => $trait->value,
                'value_label' => $valueLabel,
                'strength' => $trait->strength,
                'confidence' => $trait->confidence,
            ];
        }

        $dislikes = [];
        foreach (array_slice($exported->dislikes, 0, 5) as $trait) {
            $attr = $taxonomyByKey->get($trait->attribute);
            $valueLabel = $attr?->options[$trait->value] ?? $trait->value;

            $dislikes[] = [
                'attribute' => $trait->attribute,
                'label' => $attr->label ?? $trait->attribute,
                'group' => $attr?->group,
                'value' => $trait->value,
                'value_label' => $valueLabel,
                'strength' => $trait->strength,
                'confidence' => $trait->confidence,
            ];
        }

        $unclearItems = [];
        foreach ($exported->unclear as $entry) {
            $attr = $taxonomyByKey->get($entry->attribute);
            $unclearItems[] = [
                'attribute' => $entry->attribute,
                'label' => $attr->label ?? $entry->attribute,
                'group' => $attr?->group,
                'core' => $attr->core ?? false,
                'confidence' => $entry->confidence,
            ];
        }

        usort($unclearItems, static function (array $a, array $b): int {
            $coreCmp = ($b['core'] ? 1 : 0) <=> ($a['core'] ? 1 : 0);
            if ($coreCmp !== 0) {
                return $coreCmp;
            }

            return $a['confidence'] <=> $b['confidence'];
        });

        $unclearTop = array_slice($unclearItems, 0, 5);
        $unclearGroups = array_values(array_unique(array_filter(array_map(
            static fn (array $item): ?string => $item['group'],
            $unclearItems,
        ))));

        $chips = [];
        foreach (array_slice($likes, 0, 3) as $like) {
            $chips[] = [
                'kind' => 'like',
                'attribute' => $like['attribute'],
                'label' => sprintf('%s: %s', $like['label'], $like['value_label']),
            ];
        }

        $unclearSlots = max(1, 5 - count($chips));
        foreach (array_slice($unclearTop, 0, $unclearSlots) as $unclear) {
            if (count($chips) >= 5) {
                break;
            }
            $chips[] = [
                'kind' => 'unclear',
                'attribute' => $unclear['attribute'],
                'label' => $unclear['label'],
            ];
        }

        return [
            'session_id' => $session->id,
            'round' => $session->round,
            'likes' => $likes,
            'dislikes' => $dislikes,
            'unclear' => $unclearTop,
            'unclear_groups' => $unclearGroups,
            'chips' => $chips,
            'convergence' => is_array($session->convergence) ? $session->convergence : [],
        ];
    }

    /**
     * Rebuild a session's posterior and convergence deterministically from its non-undone swipes.
     */
    public function replay(EvaluationSession $session, bool $persist = true): Posterior
    {
        return DB::transaction(function () use ($session, $persist): Posterior {
            $lockedSession = EvaluationSession::query()
                ->whereKey($session->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $space = $this->featureSpaces->build($lockedSession->taxonomy_version);
            $settings = $this->settingsFactory->fromSession($lockedSession);

            $prior = $this->resolveInitialPosteriorForReplay($lockedSession, $space, $settings);
            $posterior = $prior;

            /** @var list<Swipe> $swipes */
            $swipes = Swipe::query()
                ->where('session_id', $lockedSession->id)
                ->notUndone()
                ->orderBy('round')
                ->orderBy('position')
                ->orderBy('id')
                ->with('design')
                ->get()
                ->values()
                ->all();

            $designIds = [];
            foreach ($swipes as $swipe) {
                if ($swipe->design_id !== null) {
                    $designIds[] = $swipe->design_id;
                }
            }
            $itemsById = $this->loader->loadByIds(array_values(array_unique($designIds)), $space, $settings, $lockedSession->taxonomy_version);

            $model = new PreferenceModel($settings);
            $convergence = new Convergence($settings);
            $observations = [];
            $records = [];
            $previousMeter = null;
            $lastRefittedObsCount = -1;

            foreach ($swipes as $index => $swipe) {
                $item = $swipe->design_id !== null ? ($itemsById[$swipe->design_id] ?? null) : null;
                if ($item === null) {
                    if ($swipe->design === null) {
                        continue;
                    }
                    $item = $this->loader->loadOne($swipe->design, $space, $settings, $lockedSession->taxonomy_version);
                }

                $features = $item->features();
                $prediction = $model->predict($posterior, $features);
                $engineVerdict = self::toEngineVerdict($swipe->verdict);

                $posterior = $model->update($posterior, $features, $engineVerdict);

                if ($swipe->verdict !== SwipeVerdict::Skip && is_array($swipe->chips) && $swipe->chips !== []) {
                    $posterior = $this->applyChipUpdates(
                        $model,
                        $posterior,
                        $features,
                        $space,
                        $engineVerdict,
                        $this->normalizeChips($swipe->chips),
                        $lockedSession,
                        $settings,
                    );
                }

                if (is_array($swipe->parsed_signals) && ($swipe->parsed_signals['actionable'] ?? false) === true) {
                    $posterior = $this->applyParsedCommentSignals(
                        $model,
                        $posterior,
                        $features,
                        $space,
                        $swipe->parsed_signals,
                        $settings,
                    );
                }

                foreach ($this->observationsForSwipe($swipe, $features, $space, $lockedSession, $settings) as $obs) {
                    $observations[] = $obs;
                }

                $records[] = new SwipeRecord($engineVerdict, $prediction->probability, $swipe->round);

                $nextSwipe = $swipes[$index + 1] ?? null;
                $roundEndedHere = $nextSwipe !== null
                    ? $nextSwipe->round > $swipe->round
                    : $lockedSession->round > $swipe->round;

                if ($roundEndedHere && $observations !== []) {
                    $posterior = $model->refit($prior, $observations, $posterior);
                    $lastRefittedObsCount = count($observations);
                }

                $stepReport = $convergence->assess($posterior, $space, $records, $previousMeter);
                $previousMeter = $stepReport->meter;
            }

            if ($lockedSession->status === SessionStatus::Concluded && $observations !== [] && count($observations) !== $lastRefittedObsCount) {
                $posterior = $model->refit($prior, $observations, $posterior);
            }

            $finalReport = $convergence->assess($posterior, $space, $records, $previousMeter);

            if ($persist) {
                $lockedSession->feature_space_hash = $space->hash();
                $lockedSession->posterior = $posterior->toArray();
                $lockedSession->convergence = ConvergenceFormatter::toArray($finalReport);

                $flags = is_array($lockedSession->flags) ? $lockedSession->flags : [];
                $flags['mixed_taste'] = $finalReport->mixedTaste;
                $lockedSession->flags = $flags;

                $lockedSession->save();
            }

            return $posterior;
        });
    }

    /**
     * Apply parsed comment signals onto a posterior (used by both ParseSwipeCommentJob and replay()).
     *
     * @param  array<string, mixed>  $parsedSignals
     */
    public function applyParsedCommentSignals(
        PreferenceModel $model,
        Posterior $posterior,
        FeatureVector $features,
        FeatureSpace $space,
        array $parsedSignals,
        Settings $settings,
    ): Posterior {
        $groups = $parsedSignals['groups'] ?? null;
        if (! is_array($groups)) {
            return $posterior;
        }

        foreach ($groups as $groupName => $entry) {
            if (! is_string($groupName) || ! is_array($entry)) {
                continue;
            }

            $direction = $entry['applied_direction'] ?? null;
            if ($direction === 'like') {
                $posterior = $model->updateFocused($posterior, $features, $space, Verdict::Like, [$groupName], $settings->commentSignalWeight);
            } elseif ($direction === 'dislike') {
                $posterior = $model->updateFocused($posterior, $features, $space, Verdict::Dislike, [$groupName], $settings->commentSignalWeight);
            }
        }

        return $posterior;
    }

    public static function toEngineVerdict(SwipeVerdict $verdict): Verdict
    {
        return match ($verdict) {
            SwipeVerdict::Like => Verdict::Like,
            SwipeVerdict::SuperLike => Verdict::SuperLike,
            SwipeVerdict::Dislike => Verdict::Dislike,
            SwipeVerdict::Skip => Verdict::Skip,
        };
    }

    /**
     * @param  list<string>  $seenIds
     * @param  list<string>  $focus
     * @return list<string>
     */
    private function buildRoundIds(
        EvaluationSession $session,
        Posterior $posterior,
        FeatureSpace $space,
        Settings $settings,
        array $seenIds,
        array $focus = [],
    ): array {
        $candidates = $this->loader->loadPublishedCandidates($space, $settings, $session->taxonomy_version, $seenIds);
        if ($candidates === []) {
            return [];
        }

        $seed = $session->seed ?? 1;
        $rng = Math::deterministicRandomizer("{$seed}:round:{$session->round}");
        $selector = new Selector(
            settings: $settings,
            acquisition: $this->settingsFactory->acquisitionStrategy($space, $session),
            space: $space,
        );

        $selected = $selector->nextRound(
            posterior: $posterior,
            candidates: $candidates,
            seen: $seenIds,
            policy: SelectionPolicy::fromSettings($settings, focus: $focus),
            rng: $rng,
            clusterAssignments: $this->stats->exploreClusterAssignments($settings),
        );

        return array_map(
            static fn (Item $item): string => $item->id(),
            $selected,
        );
    }

    /**
     * Refit the session posterior over all active swipes (verdict, chip, and comment observations).
     *
     * @param  Collection<int, Swipe>  $swipes
     */
    private function refitPosteriorFromSwipes(
        EvaluationSession $session,
        Posterior $prior,
        Collection $swipes,
        FeatureSpace $space,
        Settings $settings,
        ?Posterior $initialGuess = null,
    ): Posterior {
        if ($swipes->isEmpty()) {
            return $prior;
        }

        $designIds = [];
        foreach ($swipes as $swipe) {
            if ($swipe->design_id !== null) {
                $designIds[] = $swipe->design_id;
            }
        }
        $itemsById = $this->loader->loadByIds(array_values(array_unique($designIds)), $space, $settings, $session->taxonomy_version);

        $observations = [];
        foreach ($swipes as $swipe) {
            $item = $swipe->design_id !== null ? ($itemsById[$swipe->design_id] ?? null) : null;
            if ($item === null) {
                if ($swipe->design === null) {
                    continue;
                }
                $item = $this->loader->loadOne($swipe->design, $space, $settings, $session->taxonomy_version);
            }

            foreach ($this->observationsForSwipe($swipe, $item->features(), $space, $session, $settings) as $obs) {
                $observations[] = $obs;
            }
        }

        if ($observations === []) {
            return $prior;
        }

        return (new PreferenceModel($settings))->refit($prior, $observations, $initialGuess);
    }

    /**
     * Build SwipeObservations for one active swipe: verdict, focused chip signals, and focused comment signals.
     *
     * @return list<SwipeObservation>
     */
    private function observationsForSwipe(
        Swipe $swipe,
        FeatureVector $features,
        FeatureSpace $space,
        EvaluationSession $session,
        Settings $settings,
    ): array {
        $observations = [];
        $engineVerdict = self::toEngineVerdict($swipe->verdict);

        if ($engineVerdict !== Verdict::Skip) {
            $observations[] = new SwipeObservation($features, $engineVerdict);

            if (is_array($swipe->chips) && $swipe->chips !== []) {
                foreach ($this->normalizeChips($swipe->chips) as $chip) {
                    $resolved = $this->resolveChipUpdate($chip, $engineVerdict, $space, $session);
                    if ($resolved === null) {
                        continue;
                    }

                    $observations[] = new SwipeObservation(
                        $features->masked($resolved['indices']),
                        $resolved['verdict'],
                        $settings->chipWeight,
                    );
                }
            }
        }

        if (is_array($swipe->parsed_signals) && ($swipe->parsed_signals['actionable'] ?? false) === true) {
            $groups = $swipe->parsed_signals['groups'] ?? null;
            if (is_array($groups)) {
                foreach ($groups as $groupName => $entry) {
                    if (! is_string($groupName) || ! is_array($entry)) {
                        continue;
                    }

                    $commentVerdict = match ($entry['applied_direction'] ?? null) {
                        'like' => Verdict::Like,
                        'dislike' => Verdict::Dislike,
                        default => null,
                    };

                    if ($commentVerdict === null) {
                        continue;
                    }

                    $indices = $space->focusMask([$groupName]);
                    if ($indices === []) {
                        continue;
                    }

                    $observations[] = new SwipeObservation(
                        $features->masked($indices),
                        $commentVerdict,
                        $settings->commentSignalWeight,
                    );
                }
            }
        }

        return $observations;
    }

    /**
     * Resolve a chip into its target feature indices and effective engine verdict, or null when no-op.
     *
     * @return array{targets: list<string>, indices: list<int>, verdict: Verdict}|null
     */
    private function resolveChipUpdate(
        string $chip,
        Verdict $swipeVerdict,
        FeatureSpace $space,
        EvaluationSession $session,
    ): ?array {
        $mapping = $this->settingsFactory->resolveChip($chip, $session);
        if ($mapping === null || $mapping['targets'] === [] || $mapping['direction'] === 'none') {
            return null;
        }

        $indices = $space->focusMask($mapping['targets']);
        if ($indices === []) {
            return null;
        }

        $chipVerdict = match ($mapping['direction']) {
            'negative' => Verdict::Dislike,
            'positive' => Verdict::Like,
            default => $swipeVerdict->isPositive() ? Verdict::Like : Verdict::Dislike,
        };

        return [
            'targets' => $mapping['targets'],
            'indices' => $indices,
            'verdict' => $chipVerdict,
        ];
    }

    /**
     * Resolve the session's initial prior before any swipes in this session were recorded.
     *
     * @param  Collection<int, Swipe>  $activeSwipes
     */
    private function resolveInitialPosterior(
        EvaluationSession $session,
        Collection $activeSwipes,
        FeatureSpace $space,
        Settings $settings,
    ): Posterior {
        $firstSwipe = $activeSwipes->first();
        if ($firstSwipe instanceof Swipe && is_array($firstSwipe->posterior_before) && $firstSwipe->posterior_before !== []) {
            return PosteriorCodec::decode($firstSwipe->posterior_before, $space, $settings);
        }

        return $this->resolveInitialPosteriorForReplay($session, $space, $settings);
    }

    /**
     * @param  list<string>  $chips
     */
    private function applyChipUpdates(
        PreferenceModel $model,
        Posterior $posterior,
        FeatureVector $features,
        FeatureSpace $space,
        Verdict $verdict,
        array $chips,
        EvaluationSession $session,
        Settings $settings,
    ): Posterior {
        foreach ($chips as $chip) {
            $resolved = $this->resolveChipUpdate($chip, $verdict, $space, $session);
            if ($resolved === null) {
                continue;
            }

            $posterior = $model->updateFocused(
                posterior: $posterior,
                features: $features,
                space: $space,
                verdict: $resolved['verdict'],
                focusTargets: $resolved['targets'],
                weight: $settings->chipWeight,
            );
        }

        return $posterior;
    }

    /**
     * @param  Collection<int, Swipe>  $swipes
     */
    private function assessConvergence(
        Posterior $posterior,
        FeatureSpace $space,
        Settings $settings,
        Collection $swipes,
        ?float $previousMeter,
    ): ConvergenceReport {
        $records = [];
        foreach ($swipes as $swipe) {
            $records[] = new SwipeRecord(
                self::toEngineVerdict($swipe->verdict),
                $swipe->predicted_p ?? 0.5,
                $swipe->round,
            );
        }

        return (new Convergence($settings))->assess($posterior, $space, $records, $previousMeter);
    }

    /**
     * @param  Collection<int, Swipe>  $swipes
     */
    private function assessConvergenceFresh(
        Posterior $posterior,
        FeatureSpace $space,
        Settings $settings,
        Collection $swipes,
    ): ConvergenceReport {
        $records = [];

        foreach ($swipes as $swipe) {
            $records[] = new SwipeRecord(
                self::toEngineVerdict($swipe->verdict),
                $swipe->predicted_p ?? 0.5,
                $swipe->round,
            );
        }

        return (new Convergence($settings))->assess($posterior, $space, $records, null);
    }

    private function resolveInitialPosteriorForReplay(
        EvaluationSession $session,
        FeatureSpace $space,
        Settings $settings,
    ): Posterior {
        if ($session->start_mode === SessionStartMode::FromProject) {
            $profile = $session->startFromProfile;
            $inherited = $profile !== null
                ? PosteriorCodec::fromInheritedProfile($profile->effective_weights, $profile->export, $space, $settings)
                : null;

            if ($inherited !== null) {
                return $inherited;
            }
        }

        if ($session->start_mode === SessionStartMode::Continue) {
            $previousSession = EvaluationSession::query()
                ->where('project_id', $session->project_id)
                ->where('id', '!=', $session->id)
                ->where('created_at', '<=', $session->created_at ?? now())
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->first();

            if ($previousSession !== null && is_array($previousSession->posterior) && $previousSession->posterior !== []) {
                return PosteriorCodec::decode($previousSession->posterior, $space, $settings);
            }

            $firstSwipe = Swipe::query()
                ->where('session_id', $session->id)
                ->notUndone()
                ->orderBy('round')
                ->orderBy('position')
                ->orderBy('id')
                ->first();

            if ($firstSwipe !== null && is_array($firstSwipe->posterior_before)) {
                return PosteriorCodec::decode($firstSwipe->posterior_before, $space, $settings);
            }
        }

        return Posterior::initial($space, $settings);
    }

    /**
     * @return array<string, mixed>
     */
    private function formatCard(Design $design, bool $hideSource): array
    {
        $capture = $design->currentCapture;
        $diskName = (string) config('taste.storage.disk', 'taste');
        $disk = Storage::disk($diskName);

        $urlFor = static fn (?string $path): ?string => ($path !== null && $path !== '') ? $disk->url($path) : null;

        return [
            'design_id' => $design->id,
            'capture_id' => $design->current_capture_id,
            'fold_path' => $capture?->fold_path,
            'full_path' => $capture?->full_path,
            'mobile_path' => $capture?->mobile_path,
            'thumb_path' => $capture?->thumb_path,
            'fold_url' => $urlFor($capture?->fold_path),
            'full_url' => $urlFor($capture?->full_path),
            'mobile_url' => $urlFor($capture?->mobile_path),
            'thumb_url' => $urlFor($capture?->thumb_path),
            'blurhash' => $capture?->blurhash,
            'headline_summary' => $design->headline_summary,
            'description' => $design->description,
            'site_name' => $hideSource ? null : $design->site_name,
            'url' => $hideSource ? null : $design->url,
            'source' => [
                'site_name' => $design->site_name,
                'url' => $design->url,
            ],
        ];
    }

    /**
     * @param  array<array-key, mixed>  $chips
     * @return list<string>
     */
    private function normalizeChips(array $chips): array
    {
        $clean = [];
        foreach ($chips as $chip) {
            if (is_string($chip)) {
                $trimmed = trim($chip);
                if ($trimmed !== '') {
                    $clean[] = $trimmed;
                }
            }
        }

        return array_values(array_unique($clean));
    }

    private function normalizeComment(?string $comment): ?string
    {
        if ($comment === null) {
            return null;
        }

        $trimmed = trim($comment);

        return $trimmed === '' ? null : $trimmed;
    }
}
