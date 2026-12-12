<?php

declare(strict_types=1);

namespace App\Services\Taste;

use App\Enums\Taste\SessionStatus;
use App\Enums\Taste\SwipeVerdict;
use App\Exceptions\Taste\InvalidLifecycleTransitionException;
use App\Models\Taste\Design;
use App\Models\Taste\EvaluationSession;
use App\Models\Taste\Profile;
use App\Models\Taste\Swipe;
use App\Models\User;
use App\Services\Taste\Contracts\SwipeSessionDriver;
use App\Services\Taste\Data\FinishSessionResult;
use App\Services\Taste\Data\RecordSwipeInput;
use App\Services\Taste\Data\RecordSwipeResult;
use App\Services\Taste\Data\SwipeCardData;
use App\Services\Taste\Data\SwipeCardSourceData;
use App\Services\Taste\Data\SwipeConfidenceData;
use App\Services\Taste\Data\SwipeNextResponse;
use App\Services\Taste\Data\SwipeRoundData;
use App\Services\Taste\Data\SwipeSummaryChipData;
use App\Services\Taste\Data\SwipeSummaryData;
use App\Services\Taste\Data\UndoSwipeResult;
use App\Services\Taste\Evaluation\EngineSettingsFactory;
use App\Services\Taste\Evaluation\FeatureSpaceBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Real SwipeSessionDriver backed by W9's EvaluateService and preference-engine.
 */
final readonly class EvaluateSwipeSessionDriver implements SwipeSessionDriver
{
    private const string ROUND_BREAK_FLAG = 'round_break_pending';

    public function __construct(
        private EvaluateService $evaluate,
        private FeatureSpaceBuilder $featureSpaces,
        private EngineSettingsFactory $settingsFactory,
        private CaptureMediaUrlResolver $mediaUrlResolver,
    ) {}

    public function next(EvaluationSession $session, bool $advance = false): SwipeNextResponse
    {
        $freshSession = EvaluationSession::query()->whereKey($session->getKey())->firstOrFail();

        if ($freshSession->status === SessionStatus::Archived) {
            throw new InvalidLifecycleTransitionException('Archived sessions cannot be swiped.');
        }

        if (! $this->featureSpaces->hasModelAttributes($freshSession->taxonomy_version)) {
            $totalSwipes = $this->totalSwipesCount($freshSession);
            $minSwipes = $this->minSwipes($freshSession);
            $maxSwipes = $this->maxSwipes($freshSession);

            return new SwipeNextResponse(
                sessionId: $freshSession->id,
                sessionStatus: $freshSession->status->value,
                round: new SwipeRoundData(
                    round: $freshSession->round,
                    position: 0,
                    roundSize: 0,
                    remainingInRound: 0,
                    roundComplete: false,
                    totalSwipes: $totalSwipes,
                    minSwipes: $minSwipes,
                    maxSwipes: $maxSwipes,
                ),
                confidence: $this->confidenceFromArray(
                    is_array($freshSession->convergence) ? $freshSession->convergence : [],
                    $minSwipes,
                ),
                canFinish: false,
                canUndo: false,
                hideSource: $this->hideSource($freshSession),
                emptyLibrary: $totalSwipes === 0,
                exhaustedLibrary: $totalSwipes > 0,
                card: null,
                prefetch: [],
                roundSummary: null,
                telemetry: $this->telemetry($freshSession),
            );
        }

        $flags = is_array($freshSession->flags) ? $freshSession->flags : [];
        $pendingBreakRound = isset($flags[self::ROUND_BREAK_FLAG]) && is_numeric($flags[self::ROUND_BREAK_FLAG])
            ? (int) $flags[self::ROUND_BREAK_FLAG]
            : null;

        if ($pendingBreakRound !== null && $freshSession->status === SessionStatus::Running) {
            if ($advance) {
                unset($flags[self::ROUND_BREAK_FLAG]);
                $freshSession->flags = $flags;
                $freshSession->save();
            } else {
                $completedRound = max(0, $pendingBreakRound - 1);
                $completedCount = Swipe::query()
                    ->where('session_id', $freshSession->id)
                    ->notUndone()
                    ->inRound($completedRound)
                    ->count();
                $totalSwipes = $this->totalSwipesCount($freshSession);
                $nonSkipSwipes = $this->nonSkipSwipesCount($freshSession);
                $minSwipes = $this->minSwipes($freshSession);

                return new SwipeNextResponse(
                    sessionId: $freshSession->id,
                    sessionStatus: $freshSession->status->value,
                    round: new SwipeRoundData(
                        round: $completedRound,
                        position: $completedCount,
                        roundSize: $completedCount,
                        remainingInRound: 0,
                        roundComplete: true,
                        totalSwipes: $totalSwipes,
                        minSwipes: $minSwipes,
                        maxSwipes: $this->maxSwipes($freshSession),
                    ),
                    confidence: $this->confidenceFromArray(
                        is_array($freshSession->convergence) ? $freshSession->convergence : [],
                        $minSwipes,
                    ),
                    canFinish: $nonSkipSwipes >= $minSwipes,
                    canUndo: $this->canUndo($freshSession),
                    hideSource: $this->hideSource($freshSession),
                    emptyLibrary: false,
                    exhaustedLibrary: false,
                    card: null,
                    prefetch: [],
                    roundSummary: $this->summary($freshSession),
                    telemetry: $this->telemetry($freshSession),
                );
            }
        }

        $raw = $this->evaluate->next($freshSession);
        $updated = EvaluationSession::query()->whereKey($freshSession->getKey())->firstOrFail();

        $totalSwipes = $this->totalSwipesCount($updated);
        $nonSkipSwipes = $this->nonSkipSwipesCount($updated);
        $minSwipes = $this->minSwipes($updated);
        $maxSwipes = $this->maxSwipes($updated);

        $cardIds = [];
        if (is_array($raw['current'] ?? null) && is_string($raw['current']['design_id'] ?? null)) {
            $cardIds[] = $raw['current']['design_id'];
        }
        foreach ((array) ($raw['prefetch'] ?? []) as $entry) {
            if (is_array($entry) && is_string($entry['design_id'] ?? null)) {
                $cardIds[] = $entry['design_id'];
            }
        }

        $designsById = $cardIds !== []
            ? Design::query()
                ->whereIn('id', $cardIds)
                ->with(['currentCapture', 'source:id,name'])
                ->get()
                ->keyBy('id')
            : collect();

        $cards = [];
        foreach ($cardIds as $id) {
            $design = $designsById->get($id);
            if ($design instanceof Design) {
                $cards[] = $this->formatCard($design);
            }
        }

        $card = $cards[0] ?? null;
        $prefetch = array_slice($cards, 1);

        $roundNumber = is_numeric($raw['round'] ?? null) ? (int) $raw['round'] : $updated->round;
        $position = is_numeric($raw['position'] ?? null) ? (int) $raw['position'] : 0;
        $roundSize = is_numeric($raw['round_size'] ?? null) ? (int) $raw['round_size'] : 0;
        $remaining = is_numeric($raw['remaining_in_round'] ?? null) ? (int) $raw['remaining_in_round'] : 0;
        $convergence = is_array($raw['convergence'] ?? null) ? $raw['convergence'] : [];

        $emptyLibrary = $totalSwipes === 0 && $card === null && $updated->status === SessionStatus::Running;
        $exhaustedLibrary = $totalSwipes > 0 && $card === null && $updated->status === SessionStatus::Running;

        return new SwipeNextResponse(
            sessionId: $updated->id,
            sessionStatus: $updated->status->value,
            round: new SwipeRoundData(
                round: $roundNumber,
                position: $position,
                roundSize: $roundSize,
                remainingInRound: $remaining,
                roundComplete: false,
                totalSwipes: $totalSwipes,
                minSwipes: $minSwipes,
                maxSwipes: $maxSwipes,
            ),
            confidence: $this->confidenceFromArray($convergence, $minSwipes),
            canFinish: $updated->status === SessionStatus::Running && $nonSkipSwipes >= $minSwipes,
            canUndo: $this->canUndo($updated),
            hideSource: $this->hideSource($updated),
            emptyLibrary: $emptyLibrary,
            exhaustedLibrary: $exhaustedLibrary,
            card: $card,
            prefetch: $prefetch,
            roundSummary: null,
            telemetry: $this->telemetry($updated),
        );
    }

    public function recordSwipe(EvaluationSession $session, RecordSwipeInput $input, ?User $actor = null): RecordSwipeResult
    {
        return DB::transaction(function () use ($session, $input, $actor): RecordSwipeResult {
            $locked = EvaluationSession::query()
                ->whereKey($session->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status === SessionStatus::Archived) {
                throw new InvalidLifecycleTransitionException('Archived sessions cannot be swiped.');
            }

            $expectedKey = "{$locked->id}:{$input->designId}";
            if ($input->idempotencyKey !== $expectedKey) {
                throw new InvalidLifecycleTransitionException('Idempotency key must match session_id:design_id.');
            }

            $existing = Swipe::query()
                ->where('session_id', $locked->id)
                ->where('design_id', $input->designId)
                ->notUndone()
                ->first();

            if ($existing === null && $locked->status === SessionStatus::Running) {
                if (is_array($locked->round_queue) && $locked->round_queue !== [] && ! in_array($input->designId, $locked->round_queue, true)) {
                    throw new InvalidLifecycleTransitionException('Design is not part of the active round queue.');
                }
            }

            $roundBefore = $locked->round;
            $queueBeforeCount = is_array($locked->round_queue) ? count($locked->round_queue) : 0;

            $result = $this->evaluate->recordSwipe(
                session: $locked,
                design: $input->designId,
                verdict: $input->verdict,
                chips: $input->chips,
                comment: $input->comment,
                dwellMs: $input->dwellMs,
                expanded: $input->expanded,
                viewedMobile: $input->viewedMobile,
                actor: $actor,
            );

            /** @var EvaluationSession $updated */
            $updated = $result['session'];
            /** @var Swipe $swipe */
            $swipe = $result['swipe'];
            $idempotent = (bool) $result['idempotent'];
            $concluded = (bool) $result['concluded'];
            $roundCompleted = (bool) $result['round_completed'];
            $convergence = $result['convergence'];

            $flags = is_array($updated->flags) ? $updated->flags : [];
            if ($roundCompleted && ! $concluded && ! $idempotent) {
                $flags[self::ROUND_BREAK_FLAG] = $updated->round;
                $updated->flags = $flags;
                $updated->save();
            }

            $totalSwipes = $this->totalSwipesCount($updated);
            $nonSkipSwipes = $this->nonSkipSwipesCount($updated);
            $minSwipes = $this->minSwipes($updated);
            $maxSwipes = $this->maxSwipes($updated);

            $pendingBreak = isset($flags[self::ROUND_BREAK_FLAG]) && is_numeric($flags[self::ROUND_BREAK_FLAG]);

            if ($roundCompleted || $pendingBreak) {
                $completedRound = $roundCompleted ? $roundBefore : max(0, $updated->round - 1);
                $completedCount = $queueBeforeCount > 0
                    ? $queueBeforeCount
                    : Swipe::query()->where('session_id', $updated->id)->notUndone()->inRound($completedRound)->count();

                $roundData = new SwipeRoundData(
                    round: $completedRound,
                    position: $completedCount,
                    roundSize: $completedCount,
                    remainingInRound: 0,
                    roundComplete: true,
                    totalSwipes: $totalSwipes,
                    minSwipes: $minSwipes,
                    maxSwipes: $maxSwipes,
                );
            } else {
                $activeDesignIds = Swipe::query()
                    ->where('session_id', $updated->id)
                    ->notUndone()
                    ->whereNotNull('design_id')
                    ->pluck('design_id')
                    ->all();
                $queue = is_array($updated->round_queue) ? $updated->round_queue : [];
                $remaining = count(array_diff($queue, $activeDesignIds));
                $roundSize = count($queue);

                $roundData = new SwipeRoundData(
                    round: $updated->round,
                    position: max(0, $roundSize - $remaining),
                    roundSize: $roundSize,
                    remainingInRound: $remaining,
                    roundComplete: false,
                    totalSwipes: $totalSwipes,
                    minSwipes: $minSwipes,
                    maxSwipes: $maxSwipes,
                );
            }

            $confidenceData = $this->confidenceFromArray($convergence, $minSwipes);
            $convergedNow = ! $idempotent && $concluded && ! $confidenceData->reachedCap;
            $reachedCapNow = ! $idempotent && $concluded && $confidenceData->reachedCap;

            return new RecordSwipeResult(
                swipeId: $swipe->id,
                designId: $input->designId,
                idempotentReplay: $idempotent,
                sessionStatus: $updated->status->value,
                round: $roundData,
                confidence: $confidenceData,
                canFinish: $updated->status === SessionStatus::Running && $nonSkipSwipes >= $minSwipes,
                canUndo: $this->canUndo($updated),
                roundJustCompleted: $roundCompleted,
                convergedNow: $convergedNow,
                reachedCapNow: $reachedCapNow,
            );
        });
    }

    public function undoLastSwipe(EvaluationSession $session, ?User $actor = null): UndoSwipeResult
    {
        return DB::transaction(function () use ($session, $actor): UndoSwipeResult {
            $locked = EvaluationSession::query()
                ->whereKey($session->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== SessionStatus::Running) {
                throw new InvalidLifecycleTransitionException('Only running sessions can undo a swipe.');
            }

            $latest = $this->latestSwipe($locked);

            if ($latest === null) {
                throw new InvalidLifecycleTransitionException('There are no swipes to undo.');
            }

            if ($latest->undone_at !== null) {
                throw new InvalidLifecycleTransitionException('Only the last swipe can be undone.');
            }

            $flags = is_array($locked->flags) ? $locked->flags : [];
            if (isset($flags[self::ROUND_BREAK_FLAG])) {
                unset($flags[self::ROUND_BREAK_FLAG]);
                $locked->flags = $flags;
                $locked->save();
            }

            $res = $this->evaluate->undoLast($locked, $actor);

            /** @var Swipe $undoneSwipe */
            $undoneSwipe = $res['undone_swipe'];
            /** @var EvaluationSession $updated */
            $updated = $res['session'];
            $convergence = $res['convergence'];

            $activeDesignIds = Swipe::query()
                ->where('session_id', $updated->id)
                ->notUndone()
                ->whereNotNull('design_id')
                ->pluck('design_id')
                ->all();
            $queue = is_array($updated->round_queue) ? $updated->round_queue : [];
            $remaining = count(array_diff($queue, $activeDesignIds));
            $roundSize = count($queue);

            $totalSwipes = $this->totalSwipesCount($updated);
            $nonSkipSwipes = $this->nonSkipSwipesCount($updated);
            $minSwipes = $this->minSwipes($updated);

            return new UndoSwipeResult(
                undoneSwipeId: $undoneSwipe->id,
                restoredDesignId: $undoneSwipe->design_id,
                sessionStatus: $updated->status->value,
                round: new SwipeRoundData(
                    round: $updated->round,
                    position: max(0, $roundSize - $remaining),
                    roundSize: $roundSize,
                    remainingInRound: $remaining,
                    roundComplete: false,
                    totalSwipes: $totalSwipes,
                    minSwipes: $minSwipes,
                    maxSwipes: $this->maxSwipes($updated),
                ),
                confidence: $this->confidenceFromArray($convergence, $minSwipes),
                canFinish: $nonSkipSwipes >= $minSwipes,
                canUndo: false,
            );
        });
    }

    public function finish(EvaluationSession $session, ?User $actor = null): FinishSessionResult
    {
        $freshSession = EvaluationSession::query()->whereKey($session->getKey())->firstOrFail();

        $flags = is_array($freshSession->flags) ? $freshSession->flags : [];
        if (isset($flags[self::ROUND_BREAK_FLAG])) {
            unset($flags[self::ROUND_BREAK_FLAG]);
            $freshSession->flags = $flags;
            $freshSession->save();
        }

        $concluded = $this->evaluate->finish($freshSession, $actor);

        $totalSwipes = $this->totalSwipesCount($concluded);
        $minSwipes = $this->minSwipes($concluded);
        $convergence = is_array($concluded->convergence) ? $concluded->convergence : [];

        return new FinishSessionResult(
            sessionId: $concluded->id,
            sessionStatus: $concluded->status->value,
            concludedAt: $concluded->concluded_at?->toIso8601String(),
            totalSwipes: $totalSwipes,
            confidence: $this->confidenceFromArray($convergence, $minSwipes),
            profileUrl: route('sunrice.admin.taste.projects.profile', $concluded->project_id, false),
            stopReason: $concluded->stop_reason?->value,
        );
    }

    public function summary(EvaluationSession $session): SwipeSummaryData
    {
        $freshSession = EvaluationSession::query()->whereKey($session->getKey())->firstOrFail();

        if ($freshSession->status === SessionStatus::Archived) {
            throw new InvalidLifecycleTransitionException('Archived sessions do not have an active summary.');
        }

        $activeSwipes = Swipe::query()
            ->where('session_id', $freshSession->id)
            ->notUndone()
            ->get(['verdict', 'comment']);

        $totalSwipes = $activeSwipes->count();
        $skippedCount = $activeSwipes->filter(static fn (Swipe $s): bool => $s->verdict === SwipeVerdict::Skip)->count();
        $commentCount = $activeSwipes->filter(static fn (Swipe $s): bool => $s->comment !== null && trim($s->comment) !== '')->count();

        $flags = is_array($freshSession->flags) ? $freshSession->flags : [];
        $displayRound = isset($flags[self::ROUND_BREAK_FLAG])
            ? max(0, $freshSession->round - 1)
            : $freshSession->round;

        $chips = [];

        if ($this->featureSpaces->hasModelAttributes($freshSession->taxonomy_version)) {
            $raw = $this->evaluate->summary($freshSession);
            $rawLikes = (array) ($raw['likes'] ?? []);
            $rawDislikes = (array) ($raw['dislikes'] ?? []);
            $rawUnclear = (array) ($raw['unclear'] ?? []);

            if ($rawLikes !== []) {
                $likeParts = array_map(
                    static fn (array $item): string => (string) ($item['value_label'] ?? $item['value'] ?? ''),
                    array_slice($rawLikes, 0, 3),
                );
                $likeParts = array_values(array_filter($likeParts, static fn (string $v): bool => $v !== ''));
                if ($likeParts !== []) {
                    $chips[] = new SwipeSummaryChipData(
                        kind: 'like',
                        label: 'Likes: '.implode(', ', $likeParts),
                        detail: 'Top positive posterior traits so far',
                    );
                }
            }

            if ($rawDislikes !== []) {
                $dislikeParts = array_map(
                    static fn (array $item): string => sprintf('%s (%s)', (string) ($item['label'] ?? $item['attribute'] ?? ''), (string) ($item['value_label'] ?? $item['value'] ?? '')),
                    array_slice($rawDislikes, 0, 2),
                );
                $chips[] = new SwipeSummaryChipData(
                    kind: 'dislike',
                    label: 'Dislikes: '.implode(', ', $dislikeParts),
                    detail: 'Signals pushing away from these traits',
                );
            }

            if ($rawUnclear !== []) {
                $unclearLabels = array_map(
                    static fn (array $item): string => strtolower((string) ($item['label'] ?? $item['attribute'] ?? '')),
                    array_slice($rawUnclear, 0, 3),
                );
                $unclearLabels = array_values(array_filter($unclearLabels, static fn (string $v): bool => $v !== ''));
                if ($unclearLabels !== []) {
                    $chips[] = new SwipeSummaryChipData(
                        kind: 'unclear',
                        label: 'Unsure: '.implode(', ', $unclearLabels),
                        detail: 'Next round will probe these axes',
                    );
                }
            }
        }

        if ($commentCount > 0 || $skippedCount > 0) {
            $parts = [];
            if ($commentCount > 0) {
                $parts[] = sprintf('%d %s', $commentCount, $commentCount === 1 ? 'note' : 'notes');
            }
            if ($skippedCount > 0) {
                $parts[] = sprintf('%d skipped', $skippedCount);
            }
            $chips[] = new SwipeSummaryChipData(
                kind: 'note',
                label: 'Signals: '.implode(' · ', $parts),
                detail: 'Included in the session model',
            );
        }

        if (count($chips) < 3) {
            if ($chips === []) {
                $chips[] = new SwipeSummaryChipData(
                    kind: 'like',
                    label: sprintf('%d %s evaluated', $totalSwipes, $totalSwipes === 1 ? 'design' : 'designs'),
                    detail: 'Building initial posterior weights',
                );
            }
            if (count($chips) < 2) {
                $chips[] = new SwipeSummaryChipData(
                    kind: 'unclear',
                    label: 'Unsure: visual style, density, typography',
                    detail: 'Needs more non-skip verdicts to settle',
                );
            }
            if (count($chips) < 3) {
                $chips[] = new SwipeSummaryChipData(
                    kind: 'note',
                    label: 'Next round: balancing learn & explore',
                    detail: 'Serving diverse unseen library picks',
                );
            }
        }

        $findings = [];
        $openQuestion = null;
        foreach (array_slice($chips, 0, 5) as $chip) {
            if ($chip->kind === 'like' || $chip->kind === 'dislike') {
                $findings[] = $chip->label;
            } elseif ($chip->kind === 'unclear' && $openQuestion === null) {
                $openQuestion = $chip->label.' — is that right for this brief?';
            }
        }
        if (count($findings) < 2) {
            $findings[] = sprintf('%d %s evaluated so far', $totalSwipes, $totalSwipes === 1 ? 'design' : 'designs');
        }
        $openQuestion ??= 'Which of these directions should we push further?';

        $nonSkip = $totalSwipes - $skippedCount;
        $nextRoundPurpose = $nonSkip >= $this->minSwipes($freshSession)
            ? 'A draft is ready to review — or keep going to sharpen the still-unresolved groups (80-rating ceiling).'
            : 'Probe the still-unresolved groups and confirm the settled ones.';

        return new SwipeSummaryData(
            round: $displayRound,
            totalSwipes: $totalSwipes,
            headline: "Here's what we're seeing so far",
            chips: array_slice($chips, 0, 5),
            skippedCount: $skippedCount,
            findings: array_slice($findings, 0, 2),
            openQuestion: $openQuestion,
            nextRoundPurpose: $nextRoundPurpose,
        );
    }

    public function keepGoing(EvaluationSession $session, ?User $actor = null): EvaluationSession
    {
        $freshSession = EvaluationSession::query()->whereKey($session->getKey())->firstOrFail();

        $flags = is_array($freshSession->flags) ? $freshSession->flags : [];
        if (isset($flags[self::ROUND_BREAK_FLAG])) {
            unset($flags[self::ROUND_BREAK_FLAG]);
            $freshSession->flags = $flags;
            $freshSession->save();
        }

        if (! $this->featureSpaces->hasModelAttributes($freshSession->taxonomy_version)) {
            return $freshSession;
        }

        return $this->evaluate->keepGoing($freshSession, $actor);
    }

    private function formatCard(Design $design): SwipeCardData
    {
        $capture = $design->currentCapture;

        return new SwipeCardData(
            designId: $design->id,
            captureId: $capture?->id,
            foldUrl: $this->mediaUrlResolver->resolve($capture, 'fold'),
            fullUrl: $this->mediaUrlResolver->resolve($capture, 'full'),
            mobileUrl: $this->mediaUrlResolver->resolve($capture, 'mobile'),
            thumbUrl: $this->mediaUrlResolver->resolve($capture, 'thumb'),
            blurhash: $capture?->blurhash,
            fullTruncated: $capture !== null && $capture->full_truncated,
            headlineSummary: $design->headline_summary,
            source: new SwipeCardSourceData(
                siteName: $design->site_name,
                url: $design->url,
                sourceName: $design->source?->name,
                industry: $design->industry,
            ),
        );
    }

    /**
     * @param  array<string, mixed>  $convergence
     */
    private function confidenceFromArray(array $convergence, int $minSwipes): SwipeConfidenceData
    {
        $rawConfidence = $convergence['meter'] ?? $convergence['confidence'] ?? 0.0;
        $confidence = is_numeric($rawConfidence) ? max(0.0, min(1.0, (float) $rawConfidence)) : 0.0;

        $estimatedRemaining = isset($convergence['estimated_remaining']) && is_numeric($convergence['estimated_remaining'])
            ? (int) $convergence['estimated_remaining']
            : ($convergence === [] ? $minSwipes : null);

        $settledGroups = isset($convergence['core_settled_count']) && is_numeric($convergence['core_settled_count'])
            ? (int) $convergence['core_settled_count']
            : 0;

        $totalCoreGroups = isset($convergence['core_total_count']) && is_numeric($convergence['core_total_count'])
            ? (int) $convergence['core_total_count']
            : 8;

        $rollingAccuracy = isset($convergence['rolling_accuracy']) && is_numeric($convergence['rolling_accuracy'])
            ? (float) $convergence['rolling_accuracy']
            : null;

        return new SwipeConfidenceData(
            confidence: round($confidence, 4),
            percent: (int) round($confidence * 100),
            estimatedRemaining: $estimatedRemaining,
            settledGroups: $settledGroups,
            totalCoreGroups: $totalCoreGroups,
            rollingAccuracy: $rollingAccuracy,
            converged: (bool) ($convergence['converged'] ?? false),
            reachedCap: (bool) ($convergence['capped'] ?? false),
            mixedTaste: (bool) ($convergence['mixed_taste'] ?? false),
            stopReason: is_string($convergence['stop_reason'] ?? null) ? $convergence['stop_reason'] : null,
        );
    }

    private function latestSwipe(EvaluationSession $session): ?Swipe
    {
        return Swipe::query()
            ->where('session_id', $session->id)
            ->orderByDesc('round')
            ->orderByDesc('position')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();
    }

    private function canUndo(EvaluationSession $session): bool
    {
        if ($session->status !== SessionStatus::Running) {
            return false;
        }

        $latest = $this->latestSwipe($session);

        return $latest !== null && $latest->undone_at === null;
    }

    private function totalSwipesCount(EvaluationSession $session): int
    {
        return Swipe::query()
            ->where('session_id', $session->id)
            ->notUndone()
            ->count();
    }

    private function nonSkipSwipesCount(EvaluationSession $session): int
    {
        return Swipe::query()
            ->where('session_id', $session->id)
            ->notUndone()
            ->where('verdict', '!=', SwipeVerdict::Skip->value)
            ->count();
    }

    private function minSwipes(EvaluationSession $session): int
    {
        return $this->settingsFactory->fromSession($session)->minSwipes;
    }

    private function maxSwipes(EvaluationSession $session): int
    {
        return $this->settingsFactory->fromSession($session)->maxSwipes;
    }

    /**
     * Server-side telemetry for the draft-at-30 flow: completion per
     * round, skips, undos, and time from session start to first draft.
     *
     * @return array<string, mixed>
     */
    private function telemetry(EvaluationSession $session): array
    {
        $active = Swipe::query()
            ->where('session_id', $session->id)
            ->notUndone()
            ->swipeKind()
            ->get(['round', 'verdict']);

        $perRound = [];
        $skips = 0;
        foreach ($active as $swipe) {
            $roundKey = (string) $swipe->round;
            $perRound[$roundKey] ??= ['total' => 0, 'non_skip' => 0, 'skips' => 0];
            $perRound[$roundKey]['total']++;
            if ($swipe->verdict === SwipeVerdict::Skip) {
                $perRound[$roundKey]['skips']++;
                $skips++;
            } else {
                $perRound[$roundKey]['non_skip']++;
            }
        }

        $undos = Swipe::query()
            ->where('session_id', $session->id)
            ->undone()
            ->swipeKind()
            ->count();

        $flags = is_array($session->flags) ? $session->flags : [];
        $firstDraftAt = is_string($flags['first_draft_at'] ?? null) ? $flags['first_draft_at'] : null;
        if ($firstDraftAt === null) {
            $firstProfile = Profile::query()
                ->where('session_id', $session->id)
                ->orderBy('created_at')
                ->first(['created_at']);
            $firstDraftAt = $firstProfile?->created_at?->toIso8601String();
        }

        $secondsToFirstDraft = null;
        if ($firstDraftAt !== null && $session->created_at !== null) {
            $secondsToFirstDraft = max(0, (int) round(Carbon::parse($firstDraftAt)->diffInSeconds($session->created_at, absolute: true)));
        }

        return [
            'rounds' => $perRound,
            'skips' => $skips,
            'undos' => $undos,
            'non_skip_swipes' => $active->count() - $skips,
            'first_draft_at' => $firstDraftAt,
            'seconds_to_first_draft' => $secondsToFirstDraft,
        ];
    }

    private function hideSource(EvaluationSession $session): bool
    {
        if (isset($session->settings['hide_source_while_swiping'])) {
            return (bool) $session->settings['hide_source_while_swiping'];
        }

        return (bool) config('taste.selection.hide_source_while_swiping', true);
    }
}
