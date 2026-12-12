<?php

declare(strict_types=1);

namespace App\Services\Taste;

use App\Enums\Taste\SessionStartMode;
use App\Enums\Taste\SessionStatus;
use App\Enums\Taste\SwipeKind;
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
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use TasteLab\PreferenceEngine\Config\Settings;
use TasteLab\PreferenceEngine\Convergence\Convergence;
use TasteLab\PreferenceEngine\Convergence\StopReason;
use TasteLab\PreferenceEngine\Convergence\SwipeRecord;
use TasteLab\PreferenceEngine\Evaluation\EvidenceEngine;
use TasteLab\PreferenceEngine\Export\ProfileExporter;
use TasteLab\PreferenceEngine\Feature\FeatureSpace;
use TasteLab\PreferenceEngine\Feature\FeatureVector;
use TasteLab\PreferenceEngine\Model\Posterior;
use TasteLab\PreferenceEngine\Model\PreferenceModel;
use TasteLab\PreferenceEngine\Model\SwipeObservation;
use TasteLab\PreferenceEngine\Model\Verdict;
use TasteLab\PreferenceEngine\Selection\SelectionPolicy;
use TasteLab\PreferenceEngine\Selection\SelectionRole;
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

                $activeSwipes = new Collection;
                if ($swipedIds !== []) {
                    $activeSwipes = self::orderedEvidenceQuery($lockedSession->id)
                        ->notUndone()
                        ->get();
                    $prior = $this->resolveInitialPosterior($lockedSession, $activeSwipes, $space, $settings);
                    $posterior = $this->refitPosteriorFromSwipes($lockedSession, $prior, $activeSwipes, $space, $settings, $posterior);
                    $lockedSession->posterior = $posterior->toArray();
                }

                $remainingIds = $this->buildRoundIds($lockedSession, $posterior, $space, $settings, $swipedIds);
                $lockedSession->round_queue = $remainingIds;

                if ($remainingIds === [] && $swipedIds !== []) {
                    // Pool exhausted: run the one final assessment. It
                    // concludes only at/above the non-skip minimum;
                    // below it the session stays running (exhausted)
                    // with an explicit insufficient stop reason.
                    $prior = $this->resolveInitialPosterior($lockedSession, $activeSwipes, $space, $settings);
                    $evidence = $this->evidenceForSwipes($activeSwipes, $space, $settings, $lockedSession);
                    $previousMeter = isset($lockedSession->convergence['meter']) && is_numeric($lockedSession->convergence['meter'])
                        ? (float) $lockedSession->convergence['meter']
                        : null;
                    $outcome = (new EvidenceEngine($settings))->finalAssess(
                        $prior,
                        $posterior,
                        $space,
                        $evidence['observations'],
                        $evidence['records'],
                        $previousMeter,
                        StopReason::PoolExhausted,
                    );
                    $posterior = $outcome->posterior;
                    $lockedSession->posterior = $posterior->toArray();
                    $lockedSession->convergence = ConvergenceFormatter::toArray($outcome->report, $outcome->stopReason);
                    $lockedSession->stop_reason = $outcome->stopReason;

                    $flags = is_array($lockedSession->flags) ? $lockedSession->flags : [];
                    $flags['mixed_taste'] = $outcome->report->mixedTaste;
                    $lockedSession->flags = $flags;
                    $lockedSession->save();

                    if ($outcome->shouldStop()) {
                        $lockedSession = $this->sessionService->conclude($lockedSession);
                    }
                } else {
                    $lockedSession->save();
                }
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
                $initial = Posterior::initial($space, $settings);
                $lockedSession->posterior = $initial->toArray();
                $lockedSession->initial_posterior ??= $initial->toArray();
                $lockedSession->feature_space_hash = $space->hash();
            }

            $posteriorBefore = PosteriorCodec::decode($lockedSession->posterior, $space, $settings);
            $item = $this->loader->loadOne($designModel, $space, $settings, $lockedSession->taxonomy_version);
            $role = self::selectionRoleFor($lockedSession, $designModel->id);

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

            $revisionBefore = (int) ($lockedSession->evidence_revision ?? 0);

            $swipe = Swipe::query()->create([
                'session_id' => $lockedSession->id,
                'design_id' => $designModel->id,
                'kind' => SwipeKind::Swipe,
                'evidence_sequence' => self::nextEvidenceSequence($lockedSession->id),
                'selection_role' => $role?->value,
                'capture_id' => $designModel->current_capture_id,
                'feature_space_hash' => $item->features()->featureSpaceHash,
                'feature_vector' => self::featureSnapshot($item->features()),
                'revision_before' => $revisionBefore,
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

            $lockedSession->evidence_revision = $revisionBefore + 1;

            if ($cleanComment !== null) {
                // Register BEFORE any conclude() afterCommit below, so
                // on a queued connection the comment parse is enqueued
                // ahead of the profile writer it must reconcile with.
                $swipeId = $swipe->id;
                $projectId = $lockedSession->project_id;
                DB::afterCommit(static function () use ($swipeId, $projectId): void {
                    ParseSwipeCommentJob::dispatch($swipeId, $projectId);
                });
            }

            $activeSwipes = self::orderedEvidenceQuery($lockedSession->id)
                ->notUndone()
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
            $evidence = $this->evidenceForSwipes($activeSwipes, $space, $settings, $lockedSession);
            $engine = new EvidenceEngine($settings);

            // One evidence path: online ADF already applied above; the
            // engine refits at round boundaries and assesses the result.
            $outcome = $engine->apply(
                $prior,
                $posterior,
                $space,
                $evidence['observations'],
                $evidence['records'],
                $previousMeter,
                refit: $roundCompleted,
                initialGuess: $posterior,
            );
            $posterior = $outcome->posterior;
            $report = $outcome->report;

            $meetsMinimum = $evidence['non_skip_swipes'] >= $settings->minSwipes;

            if (! $roundCompleted && $reopenedAtSwipes === null && $outcome->stopReason !== null && $outcome->stopReason->isTerminal() && $meetsMinimum) {
                // Mid-round convergence signal: refit first and only
                // conclude if the refitted posterior still stops.
                $outcome = $engine->apply(
                    $prior,
                    $posterior,
                    $space,
                    $evidence['observations'],
                    $evidence['records'],
                    $previousMeter,
                    refit: true,
                    initialGuess: $posterior,
                );
                $posterior = $outcome->posterior;
                $report = $outcome->report;
            }

            $stopReason = $outcome->stopReason;
            $shouldConclude = $stopReason !== null
                && $stopReason->isTerminal()
                && $meetsMinimum
                && ($reopenedAtSwipes === null || $roundCompleted);

            $lockedSession->feature_space_hash = $space->hash();
            $lockedSession->posterior = $posterior->toArray();
            $lockedSession->convergence = ConvergenceFormatter::toArray($report, $stopReason);

            $flags['mixed_taste'] = $report->mixedTaste;
            $lockedSession->flags = $flags;

            $concluded = false;

            if ($shouldConclude) {
                if ($reopenedAtSwipes !== null) {
                    unset($flags['reopened_at_swipes']);
                    $lockedSession->flags = $flags;
                }

                $lockedSession->stop_reason = $stopReason;
                $lockedSession->save();
                $lockedSession = $this->sessionService->conclude($lockedSession, $actor);
                $concluded = true;
            } else {
                $poolExhaustedOutcome = null;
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

                    if ($lockedSession->round_queue === []) {
                        $poolExhaustedOutcome = $engine->finalAssess(
                            $prior,
                            $posterior,
                            $space,
                            $evidence['observations'],
                            $evidence['records'],
                            $previousMeter,
                            StopReason::PoolExhausted,
                            $posterior,
                        );
                    }
                }

                if ($poolExhaustedOutcome !== null) {
                    $posterior = $poolExhaustedOutcome->posterior;
                    $report = $poolExhaustedOutcome->report;
                    $lockedSession->posterior = $posterior->toArray();
                    $lockedSession->convergence = ConvergenceFormatter::toArray($report, $poolExhaustedOutcome->stopReason);
                    $lockedSession->stop_reason = $poolExhaustedOutcome->stopReason;
                    $flags['mixed_taste'] = $report->mixedTaste;
                    $lockedSession->flags = $flags;
                    $lockedSession->save();

                    if ($poolExhaustedOutcome->shouldStop()) {
                        if ($reopenedAtSwipes !== null) {
                            unset($flags['reopened_at_swipes']);
                            $lockedSession->flags = $flags;
                            $lockedSession->save();
                        }
                        $lockedSession = $this->sessionService->conclude($lockedSession, $actor);
                        $concluded = true;
                    }
                } else {
                    $lockedSession->save();
                }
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
                ->orderByDesc('evidence_sequence')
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

            $lockedSession->evidence_revision = (int) ($lockedSession->evidence_revision ?? 0) + 1;
            $lockedSession->stop_reason = null;

            if ($lastSwipe->round < $lockedSession->round) {
                $lockedSession->round = $lastSwipe->round;
                $lockedSession->round_queue = $lastSwipe->design_id !== null ? [$lastSwipe->design_id] : [];
            }

            $lockedSession->save();

            // Rebuild from the immutable prior + remaining snapshots
            // instead of blindly restoring posterior_before: if the
            // evidence revision moved since this swipe was recorded
            // (e.g. a delayed comment on an earlier swipe landed),
            // the snapshot predates that evidence and would resurrect
            // a stale posterior. Replay is always at least as correct
            // and matches the recorded live posteriors exactly when
            // nothing else changed.
            $this->replay($lockedSession, persist: true);
            $lockedSession = EvaluationSession::query()
                ->whereKey($lockedSession->getKey())
                ->lockForUpdate()
                ->firstOrFail();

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

            if ($lastSwipe->design_id !== null && $lastSwipe->selection_role !== null) {
                $flags = is_array($lockedSession->flags) ? $lockedSession->flags : [];
                $roles = is_array($flags['round_roles'] ?? null) ? $flags['round_roles'] : [];
                $roles[$lastSwipe->design_id] = $lastSwipe->selection_role;
                $flags['round_roles'] = $roles;
                $lockedSession->flags = $flags;
            }

            $lockedSession->save();

            return [
                'undone_swipe' => $lastSwipe,
                'session' => $lockedSession,
                'convergence' => is_array($lockedSession->convergence) ? $lockedSession->convergence : [],
            ];
        });
    }

    /**
     * User ends evaluation early (allowed once the non-skip minimum is
     * reached). Routes through the one final assessment path.
     */
    public function finish(EvaluationSession $session, ?User $actor = null): EvaluationSession
    {
        return $this->finalAssessAndConclude($session, $actor, StopReason::Manual, enforceMinimum: true);
    }

    /**
     * The one final assessment path for every finish (auto-cap handled by
     * callers with an already-refitted outcome, Finish button, project
     * panel Conclude): enforce the non-skip minimum, refit from the
     * immutable prior first, assess the refitted posterior, record the
     * explicit stop reason, and conclude only on a terminal reason.
     * Below the minimum the assessment is persisted with stop reason
     * `insufficient` and the session stays running (manual callers with
     * $enforceMinimum instead get an exception, as before).
     */
    public function finalAssessAndConclude(
        EvaluationSession $session,
        ?User $actor = null,
        ?StopReason $trigger = StopReason::Manual,
        bool $enforceMinimum = false,
    ): EvaluationSession {
        return DB::transaction(function () use ($session, $actor, $trigger, $enforceMinimum): EvaluationSession {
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

            $settings = $this->settingsFactory->fromSession($lockedSession);
            $activeSwipes = self::orderedEvidenceQuery($lockedSession->id)
                ->notUndone()
                ->get();
            $nonSkipCount = $this->nonSkipSwipeCountFrom($activeSwipes);

            if ($enforceMinimum && $nonSkipCount < $settings->minSwipes) {
                throw new InvalidLifecycleTransitionException(sprintf(
                    'Cannot finish early before reaching %d non-skip swipes (%d recorded).',
                    $settings->minSwipes,
                    $nonSkipCount,
                ));
            }

            if (! $this->featureSpaces->hasModelAttributes($lockedSession->taxonomy_version) || $activeSwipes->isEmpty()) {
                if ($nonSkipCount < $settings->minSwipes) {
                    $lockedSession->stop_reason = StopReason::Insufficient;
                    $lockedSession->save();

                    return $lockedSession;
                }

                $lockedSession->stop_reason = $trigger === StopReason::PoolExhausted
                    ? StopReason::PoolExhausted
                    : StopReason::Manual;
                $lockedSession->save();

                return $this->sessionService->conclude($lockedSession, $actor);
            }

            $space = $this->featureSpaces->build($lockedSession->taxonomy_version);
            $prior = $this->resolveInitialPosterior($lockedSession, $activeSwipes, $space, $settings);
            $initialGuess = PosteriorCodec::decode($lockedSession->posterior, $space, $settings);
            $evidence = $this->evidenceForSwipes($activeSwipes, $space, $settings, $lockedSession);
            $previousMeter = isset($lockedSession->convergence['meter']) && is_numeric($lockedSession->convergence['meter'])
                ? (float) $lockedSession->convergence['meter']
                : null;

            $outcome = (new EvidenceEngine($settings))->finalAssess(
                $prior,
                $initialGuess,
                $space,
                $evidence['observations'],
                $evidence['records'],
                $previousMeter,
                $trigger,
                $initialGuess,
            );

            $lockedSession->feature_space_hash = $space->hash();
            $lockedSession->posterior = $outcome->posterior->toArray();
            $lockedSession->convergence = ConvergenceFormatter::toArray($outcome->report, $outcome->stopReason);
            $lockedSession->stop_reason = $outcome->stopReason;

            $flags = is_array($lockedSession->flags) ? $lockedSession->flags : [];
            $flags['mixed_taste'] = $outcome->report->mixedTaste;
            $lockedSession->flags = $flags;
            $lockedSession->save();

            if (! $outcome->shouldStop()) {
                return $lockedSession;
            }

            return $this->sessionService->conclude($lockedSession, $actor);
        });
    }

    /**
     * Refit the session posterior over all active swipes, persist convergence, and conclude the session.
     * Kept for internal callers (delayed comments); routes through the
     * same final assessment and never concludes below the minimum.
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
        return $this->finalAssessAndConclude($session, $actor, StopReason::Manual, enforceMinimum: false);
    }

    /**
     * Refit (without concluding) from the immutable prior over all active
     * evidence — swipe verdicts/chips/comments plus generation-kind
     * observations — and persist posterior + convergence. Used by the
     * generation-feedback path so a vote is counted exactly once, in
     * chronological sequence, from stored feature snapshots.
     */
    public function refitFromEvidence(EvaluationSession $session): Posterior
    {
        return DB::transaction(function () use ($session): Posterior {
            $lockedSession = EvaluationSession::query()
                ->whereKey($session->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $space = $this->featureSpaces->build($lockedSession->taxonomy_version);
            $settings = $this->settingsFactory->fromSession($lockedSession);
            $activeSwipes = self::orderedEvidenceQuery($lockedSession->id)
                ->notUndone()
                ->get();

            if ($activeSwipes->isEmpty()) {
                return PosteriorCodec::decode($lockedSession->posterior, $space, $settings);
            }

            $prior = $this->resolveInitialPosterior($lockedSession, $activeSwipes, $space, $settings);
            $initialGuess = PosteriorCodec::decode($lockedSession->posterior, $space, $settings);
            $evidence = $this->evidenceForSwipes($activeSwipes, $space, $settings, $lockedSession);
            $previousMeter = isset($lockedSession->convergence['meter']) && is_numeric($lockedSession->convergence['meter'])
                ? (float) $lockedSession->convergence['meter']
                : null;

            $outcome = (new EvidenceEngine($settings))->apply(
                $prior,
                $initialGuess,
                $space,
                $evidence['observations'],
                $evidence['records'],
                $previousMeter,
                refit: true,
                initialGuess: $initialGuess,
            );

            $lockedSession->feature_space_hash = $space->hash();
            $lockedSession->posterior = $outcome->posterior->toArray();
            $lockedSession->convergence = ConvergenceFormatter::toArray($outcome->report, $outcome->stopReason);

            $flags = is_array($lockedSession->flags) ? $lockedSession->flags : [];
            $flags['mixed_taste'] = $outcome->report->mixedTaste;
            $lockedSession->flags = $flags;
            $lockedSession->save();

            return $outcome->posterior;
        });
    }

    /**
     * Reopen a concluded session ("Keep going") and ensure a fresh round is queued.
     *
     * @param  list<string>  $focus
     */
    public function keepGoing(EvaluationSession $session, ?User $actor = null, array $focus = [], ?int $roundSize = null): EvaluationSession
    {
        $reopened = $this->sessionService->reopen($session, $actor);

        return DB::transaction(function () use ($reopened, $focus, $roundSize): EvaluationSession {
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
            $locked->round_queue = $this->buildRoundIds($locked, $posterior, $space, $settings, $swipedIds, $focus, $roundSize);
            $locked->stop_reason = null;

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
    public function buildNextRound(EvaluationSession $session, array $focus = [], ?int $roundSize = null): array
    {
        return DB::transaction(function () use ($session, $focus, $roundSize): array {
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

            $ids = $this->buildRoundIds($locked, $posterior, $space, $settings, $swipedIds, $focus, $roundSize);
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
            $swipes = self::orderedEvidenceQuery($lockedSession->id)
                ->notUndone()
                ->with('design')
                ->get()
                ->values()
                ->all();

            $designIds = [];
            foreach ($swipes as $swipe) {
                if ($swipe->design_id !== null && $this->snapshotVectorForSwipe($swipe, $space) === null) {
                    $designIds[] = $swipe->design_id;
                }
            }
            $itemsById = $designIds !== []
                ? $this->loader->loadByIds(array_values(array_unique($designIds)), $space, $settings, $lockedSession->taxonomy_version)
                : [];

            $model = new PreferenceModel($settings);
            $engine = new EvidenceEngine($settings);
            $observations = [];
            $records = [];
            $previousMeter = null;
            $lastRefittedObsCount = -1;

            foreach ($swipes as $index => $swipe) {
                $features = $this->snapshotVectorForSwipe($swipe, $space);

                if ($features === null) {
                    $item = $swipe->design_id !== null ? ($itemsById[$swipe->design_id] ?? null) : null;
                    if ($item === null) {
                        if ($swipe->design === null) {
                            continue;
                        }
                        $item = $this->loader->loadOne($swipe->design, $space, $settings, $lockedSession->taxonomy_version);
                    }
                    $features = $item->features();
                }

                $prediction = $model->predict($posterior, $features);
                $engineVerdict = self::toEngineVerdict($swipe->verdict);

                $posterior = $model->update($posterior, $features, $engineVerdict);

                if ($swipe->kind === SwipeKind::Swipe && $swipe->verdict !== SwipeVerdict::Skip && is_array($swipe->chips) && $swipe->chips !== []) {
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

                if ($swipe->kind === SwipeKind::Swipe) {
                    $records[] = new SwipeRecord(
                        $engineVerdict,
                        $prediction->probability,
                        $swipe->round,
                        $swipe->selection_role !== null ? SelectionRole::tryFrom($swipe->selection_role) : null,
                        $features,
                    );
                }

                $nextSwipe = $swipes[$index + 1] ?? null;
                $roundEndedHere = $swipe->kind === SwipeKind::Swipe && ($nextSwipe !== null
                    ? $nextSwipe->round > $swipe->round
                    : $lockedSession->round > $swipe->round);

                if ($roundEndedHere && $observations !== []) {
                    $outcome = $engine->apply($prior, $posterior, $space, $observations, $records, $previousMeter, refit: true, initialGuess: $posterior);
                    $posterior = $outcome->posterior;
                    $lastRefittedObsCount = count($observations);
                }

                $stepOutcome = $engine->apply($prior, $posterior, $space, $observations, $records, $previousMeter);
                $previousMeter = $stepOutcome->report->meter;
            }

            $isConcluded = $lockedSession->status === SessionStatus::Concluded;

            if ($isConcluded && $observations !== [] && count($observations) !== $lastRefittedObsCount) {
                $finalOutcome = $engine->finalAssess(
                    $prior,
                    $posterior,
                    $space,
                    $observations,
                    $records,
                    $previousMeter,
                    $lockedSession->stop_reason ?? StopReason::Manual,
                    $posterior,
                );
            } else {
                $finalOutcome = $engine->apply($prior, $posterior, $space, $observations, $records, $previousMeter);
            }

            $posterior = $finalOutcome->posterior;
            $finalReport = $finalOutcome->report;

            if ($persist) {
                $lockedSession->feature_space_hash = $space->hash();
                $lockedSession->posterior = $posterior->toArray();
                $lockedSession->convergence = ConvergenceFormatter::toArray($finalReport, $finalOutcome->stopReason);

                if ($isConcluded && $finalOutcome->stopReason !== null) {
                    $lockedSession->stop_reason = $finalOutcome->stopReason;
                }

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
        ?int $roundSize = null,
    ): array {
        $candidates = $this->loader->loadPublishedCandidates($space, $settings, $session->taxonomy_version, $seenIds);
        if ($candidates === []) {
            $this->storeRoundRoles($session, []);

            return [];
        }

        $seed = $session->seed ?? 1;
        $rng = Math::deterministicRandomizer("{$seed}:round:{$session->round}");
        $selector = new Selector(
            settings: $settings,
            acquisition: $this->settingsFactory->acquisitionStrategy($space, $session),
            space: $space,
        );

        $policy = SelectionPolicy::fromSettings($settings, focus: $focus);
        if ($roundSize !== null && $roundSize > 0) {
            $policy = new SelectionPolicy($roundSize, $policy->learnShare, $policy->confirmShare, $policy->exploreShare, $focus);
        }

        $selected = $selector->nextRoundDetailed(
            posterior: $posterior,
            candidates: $candidates,
            seen: $seenIds,
            policy: $policy,
            rng: $rng,
            clusterAssignments: $this->stats->exploreClusterAssignments($settings),
        );

        $roles = [];
        $ids = [];
        foreach ($selected as $entry) {
            $ids[] = $entry->item->id();
            $roles[$entry->item->id()] = $entry->role->value;
        }
        $this->storeRoundRoles($session, $roles);

        return $ids;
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

        $evidence = $this->evidenceForSwipes($swipes, $space, $settings, $session);

        if ($evidence['observations'] === []) {
            return $prior;
        }

        return (new PreferenceModel($settings))->refit($prior, $evidence['observations'], $initialGuess);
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

        $role = $swipe->selection_role !== null ? SelectionRole::tryFrom($swipe->selection_role) : null;

        if ($engineVerdict !== Verdict::Skip) {
            $observations[] = new SwipeObservation(
                $features,
                $engineVerdict,
                role: $role,
                round: $swipe->round,
                predictedProbability: $swipe->predicted_p,
                sequence: $swipe->evidence_sequence,
            );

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
        // Immutable initial prior recorded at session initialization.
        // Generation feedback can never pollute this (it is written once,
        // before any evidence), unlike the legacy first-swipe fallback.
        if (is_array($session->initial_posterior) && $session->initial_posterior !== []) {
            return PosteriorCodec::decode($session->initial_posterior, $space, $settings);
        }

        $firstSwipe = $activeSwipes->first(
            static fn (Swipe $swipe): bool => $swipe->kind === SwipeKind::Swipe,
        );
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

    private function resolveInitialPosteriorForReplay(
        EvaluationSession $session,
        FeatureSpace $space,
        Settings $settings,
    ): Posterior {
        if (is_array($session->initial_posterior) && $session->initial_posterior !== []) {
            return PosteriorCodec::decode($session->initial_posterior, $space, $settings);
        }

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

            $firstSwipe = self::orderedEvidenceQuery($session->id)
                ->notUndone()
                ->swipeKind()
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
     * Immutable feature-vector snapshot persisted per swipe, so later
     * retagging of the design can never change historical evidence.
     *
     * @return array<string, mixed>
     */
    public static function featureSnapshot(FeatureVector $features): array
    {
        return [
            'feature_space_hash' => $features->featureSpaceHash,
            'feature_names' => $features->names(),
            'values' => $features->values(),
        ];
    }

    /**
     * Rebuild a FeatureVector from a stored snapshot, aligned by feature
     * name to the given space. Returns null for legacy rows without one.
     *
     * @param  array<string, mixed>|null  $snapshot
     */
    public static function vectorFromSnapshot(?array $snapshot, FeatureSpace $space): ?FeatureVector
    {
        if ($snapshot === null || $snapshot === []) {
            return null;
        }

        $names = $snapshot['feature_names'] ?? null;
        $values = $snapshot['values'] ?? null;

        if (! is_array($names) || ! is_array($values)) {
            $named = $snapshot['named'] ?? null;
            if (is_array($named)) {
                return FeatureVector::fromNamed($space, $named);
            }

            return null;
        }

        $byName = [];
        foreach ($names as $i => $name) {
            if (is_string($name) && isset($values[$i]) && is_numeric($values[$i])) {
                $byName[$name] = (float) $values[$i];
            }
        }

        return FeatureVector::fromNamed($space, $byName);
    }

    public function snapshotVectorForSwipe(Swipe $swipe, FeatureSpace $space): ?FeatureVector
    {
        return self::vectorFromSnapshot(is_array($swipe->feature_vector) ? $swipe->feature_vector : null, $space);
    }

    /**
     * Chronological evidence query: sequence first, legacy round/position
     * ordering only as a fallback for rows predating snapshots.
     *
     * @return Builder<Swipe>
     */
    public static function orderedEvidenceQuery(string $sessionId)
    {
        return Swipe::query()
            ->where('session_id', $sessionId)
            ->orderBy('evidence_sequence')
            ->orderBy('round')
            ->orderBy('position')
            ->orderBy('id');
    }

    /**
     * Next evidence sequence for a session (caller holds the session lock).
     */
    public static function nextEvidenceSequence(string $sessionId): int
    {
        $max = Swipe::query()
            ->where('session_id', $sessionId)
            ->max('evidence_sequence');

        return (is_numeric($max) ? (int) $max : 0) + 1;
    }

    public static function selectionRoleFor(EvaluationSession $session, ?string $designId): ?SelectionRole
    {
        if ($designId === null) {
            return null;
        }

        $flags = is_array($session->flags) ? $session->flags : [];
        $roles = is_array($flags['round_roles'] ?? null) ? $flags['round_roles'] : [];
        $role = $roles[$designId] ?? null;

        return is_string($role) ? SelectionRole::tryFrom($role) : null;
    }

    /**
     * @param  array<string, string>  $roles  design_id => role value
     */
    private function storeRoundRoles(EvaluationSession $session, array $roles): void
    {
        $flags = is_array($session->flags) ? $session->flags : [];
        $flags['round_roles'] = $roles;
        $session->flags = $flags;
    }

    /**
     * @param  Collection<int, Swipe>  $swipes
     * @return array{observations: list<SwipeObservation>, records: list<SwipeRecord>, non_skip_swipes: int}
     */
    private function evidenceForSwipes(
        Collection $swipes,
        FeatureSpace $space,
        Settings $settings,
        EvaluationSession $session,
    ): array {
        $designIds = [];
        foreach ($swipes as $swipe) {
            if ($swipe->design_id !== null && $this->snapshotVectorForSwipe($swipe, $space) === null) {
                $designIds[] = $swipe->design_id;
            }
        }
        $itemsById = $designIds !== []
            ? $this->loader->loadByIds(array_values(array_unique($designIds)), $space, $settings, $session->taxonomy_version)
            : [];

        $observations = [];
        $records = [];
        $nonSkip = 0;

        foreach ($swipes as $swipe) {
            $features = $this->snapshotVectorForSwipe($swipe, $space);

            if ($features === null && $swipe->design_id !== null) {
                $item = $itemsById[$swipe->design_id] ?? null;
                $features = $item?->features();
            }

            if ($features === null) {
                continue;
            }

            foreach ($this->observationsForSwipe($swipe, $features, $space, $session, $settings) as $obs) {
                $observations[] = $obs;
            }

            if ($swipe->kind === SwipeKind::Swipe) {
                $records[] = $this->recordForSwipe($swipe, $features);
                if ($swipe->verdict !== SwipeVerdict::Skip) {
                    $nonSkip++;
                }
            }
        }

        return ['observations' => $observations, 'records' => $records, 'non_skip_swipes' => $nonSkip];
    }

    private function recordForSwipe(Swipe $swipe, FeatureVector $features): SwipeRecord
    {
        $role = $swipe->selection_role !== null ? SelectionRole::tryFrom($swipe->selection_role) : null;

        return new SwipeRecord(
            self::toEngineVerdict($swipe->verdict),
            $swipe->predicted_p ?? 0.5,
            $swipe->round,
            $role,
            $features,
        );
    }

    /**
     * @param  Collection<int, Swipe>  $swipes
     */
    private function nonSkipSwipeCountFrom(Collection $swipes): int
    {
        $count = 0;
        foreach ($swipes as $swipe) {
            if ($swipe->kind === SwipeKind::Swipe && $swipe->verdict !== SwipeVerdict::Skip) {
                $count++;
            }
        }

        return $count;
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
