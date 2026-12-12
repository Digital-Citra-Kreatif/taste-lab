<?php

declare(strict_types=1);

namespace App\Services\Taste;

use App\Enums\Taste\SessionStatus;
use App\Enums\Taste\SwipeKind;
use App\Enums\Taste\SwipeVerdict;
use App\Enums\Taste\SwipeWhyChip;
use App\Exceptions\Taste\InvalidLifecycleTransitionException;
use App\Models\Taste\Design;
use App\Models\Taste\DesignAttribute;
use App\Models\Taste\EvaluationSession;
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
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Deterministic fake SwipeSessionDriver used until W9 delivers the real preference-engine driver.
 *
 * Serves published library designs in seeded random rounds, fakes a monotonic confidence
 * curve toward 1.0, and synthesizes round-break summary chips from recorded swipes and attributes.
 */
final class FakeSwipeSessionDriver implements SwipeSessionDriver
{
    public function __construct(
        private readonly EvaluationSessionService $sessions,
        private readonly CaptureMediaUrlResolver $mediaUrlResolver,
    ) {}

    public function next(EvaluationSession $session, bool $advance = false): SwipeNextResponse
    {
        return DB::transaction(function () use ($session, $advance): SwipeNextResponse {
            $locked = EvaluationSession::query()
                ->whereKey($session->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status === SessionStatus::Archived) {
                throw new InvalidLifecycleTransitionException('Archived sessions cannot be swiped.');
            }

            $activeSwipes = Swipe::query()
                ->where('session_id', $locked->id)
                ->notUndone()
                ->orderBy('round')
                ->orderBy('position')
                ->orderBy('id')
                ->get();

            $swipedIds = array_values(
                $activeSwipes
                    ->pluck('design_id')
                    ->filter(static fn (mixed $id): bool => is_string($id) && $id !== '')
                    ->all(),
            );

            $confidence = $this->computeConfidence($locked, $activeSwipes);

            if ($locked->status === SessionStatus::Concluded) {
                $roundData = $this->buildRoundData($locked, $activeSwipes, []);

                return new SwipeNextResponse(
                    sessionId: $locked->id,
                    sessionStatus: $locked->status->value,
                    round: $roundData,
                    confidence: $confidence,
                    canFinish: false,
                    canUndo: false,
                    hideSource: $this->hideSource($locked),
                    emptyLibrary: false,
                    exhaustedLibrary: false,
                    card: null,
                    prefetch: [],
                    roundSummary: null,
                );
            }

            if ($locked->round_queue === null) {
                $locked->round = 0;
                $locked->round_queue = $this->pickRoundIds($locked, 0, $swipedIds);
                $locked->convergence = $confidence->toArray();
                $locked->save();
            }

            $remainingIds = $this->remainingQueueIds($locked->round_queue ?? [], $swipedIds);

            if ($remainingIds === [] && $advance) {
                $nextRound = $locked->round + 1;
                $nextQueue = $this->pickRoundIds($locked, $nextRound, $swipedIds);
                $locked->round = $nextRound;
                $locked->round_queue = $nextQueue;
                $locked->save();
                $remainingIds = $nextQueue;
            }

            $prefetchCount = max(0, (int) config('taste.selection.prefetch_count', 3));
            $windowIds = array_slice($remainingIds, 0, 1 + $prefetchCount);

            $designsById = $windowIds !== []
                ? Design::query()
                    ->published()
                    ->whereIn('id', $windowIds)
                    ->with(['currentCapture', 'source:id,name'])
                    ->get()
                    ->keyBy('id')
                : collect();

            $cards = [];
            foreach ($windowIds as $designId) {
                $design = $designsById->get($designId);
                if ($design instanceof Design) {
                    $cards[] = $this->formatCard($design);
                }
            }

            $card = $cards[0] ?? null;
            $prefetch = array_slice($cards, 1);

            $roundData = $this->buildRoundData($locked, $activeSwipes, $remainingIds);
            $totalSwipes = $activeSwipes->count();
            $minSwipes = $this->minSwipes($locked);

            $emptyLibrary = $totalSwipes === 0 && $card === null && ($locked->round_queue ?? []) === [];
            $exhaustedLibrary = $totalSwipes > 0 && $card === null && ! $roundData->roundComplete;

            $roundSummary = $roundData->roundComplete
                ? $this->buildSummary($locked, $activeSwipes)
                : null;

            return new SwipeNextResponse(
                sessionId: $locked->id,
                sessionStatus: $locked->status->value,
                round: $roundData,
                confidence: $confidence,
                canFinish: $this->nonSkipCount($activeSwipes) >= $minSwipes,
                canUndo: $this->canUndo($locked),
                hideSource: $this->hideSource($locked),
                emptyLibrary: $emptyLibrary,
                exhaustedLibrary: $exhaustedLibrary,
                card: $card,
                prefetch: $prefetch,
                roundSummary: $roundSummary,
            );
        });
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

            if ($existing !== null) {
                $activeSwipes = Swipe::query()
                    ->where('session_id', $locked->id)
                    ->notUndone()
                    ->get();

                $swipedIds = array_values(
                    $activeSwipes
                        ->pluck('design_id')
                        ->filter(static fn (mixed $id): bool => is_string($id) && $id !== '')
                        ->all(),
                );
                $remainingIds = $this->remainingQueueIds($locked->round_queue ?? [], $swipedIds);
                $roundData = $this->buildRoundData($locked, $activeSwipes, $remainingIds);
                $confidence = $this->computeConfidence($locked, $activeSwipes);

                return new RecordSwipeResult(
                    swipeId: $existing->id,
                    designId: $input->designId,
                    idempotentReplay: true,
                    sessionStatus: $locked->status->value,
                    round: $roundData,
                    confidence: $confidence,
                    canFinish: $locked->status === SessionStatus::Running && $this->nonSkipCount($activeSwipes) >= $this->minSwipes($locked),
                    canUndo: $this->canUndo($locked),
                    roundJustCompleted: $roundData->roundComplete,
                    convergedNow: false,
                    reachedCapNow: false,
                );
            }

            if ($locked->status !== SessionStatus::Running) {
                throw new InvalidLifecycleTransitionException('Session is concluded; reopen it before recording more swipes.');
            }

            if ($locked->round_queue === null) {
                $locked->round = 0;
                $locked->round_queue = $this->pickRoundIds($locked, 0, []);
            }

            /** @var list<string> $queue */
            $queue = $locked->round_queue ?? [];
            if (! in_array($input->designId, $queue, true)) {
                throw new InvalidLifecycleTransitionException('Design is not part of the active round queue.');
            }

            $position = Swipe::query()
                ->where('session_id', $locked->id)
                ->where('round', $locked->round)
                ->notUndone()
                ->count();

            $priorPosterior = $locked->posterior;
            $priorSwipes = Swipe::query()
                ->where('session_id', $locked->id)
                ->notUndone()
                ->get();
            $priorConfidence = $this->computeConfidence($locked, $priorSwipes);

            $swipe = Swipe::query()->create([
                'session_id' => $locked->id,
                'design_id' => $input->designId,
                'round' => $locked->round,
                'position' => $position,
                'verdict' => $input->verdict,
                'chips' => $input->chips !== [] ? $input->chips : null,
                'comment' => $input->comment,
                'dwell_ms' => $input->dwellMs,
                'expanded' => $input->expanded,
                'viewed_mobile' => $input->viewedMobile,
                'predicted_p' => round(0.45 + ($priorConfidence->confidence * 0.40), 4),
                'posterior_before' => $priorPosterior,
            ]);

            $activeSwipes = $priorSwipes->push($swipe);
            $swipedIds = array_values(
                $activeSwipes
                    ->pluck('design_id')
                    ->filter(static fn (mixed $id): bool => is_string($id) && $id !== '')
                    ->all(),
            );
            $remainingIds = $this->remainingQueueIds($queue, $swipedIds);
            $confidence = $this->computeConfidence($locked, $activeSwipes);

            $likes = $activeSwipes->filter(static fn (Swipe $s): bool => $s->verdict === SwipeVerdict::Like || $s->verdict === SwipeVerdict::SuperLike)->count();
            $dislikes = $activeSwipes->filter(static fn (Swipe $s): bool => $s->verdict === SwipeVerdict::Dislike)->count();

            $locked->posterior = [
                'driver' => 'fake',
                'total_swipes' => $activeSwipes->count(),
                'likes' => $likes,
                'dislikes' => $dislikes,
                'updated_at' => now()->toIso8601String(),
            ];
            $locked->convergence = $confidence->toArray();
            $locked->save();

            $keptGoing = (bool) ($locked->flags['kept_going'] ?? false);
            $convergedNow = $confidence->converged && ! $keptGoing;
            $reachedCapNow = $confidence->reachedCap;

            if ($convergedNow || $reachedCapNow) {
                $locked = $this->sessions->conclude($locked, $actor);
            }

            $roundData = $this->buildRoundData($locked, $activeSwipes, $remainingIds);

            return new RecordSwipeResult(
                swipeId: $swipe->id,
                designId: $input->designId,
                idempotentReplay: false,
                sessionStatus: $locked->status->value,
                round: $roundData,
                confidence: $confidence,
                canFinish: $locked->status === SessionStatus::Running && $this->nonSkipCount($activeSwipes) >= $this->minSwipes($locked),
                canUndo: $locked->status === SessionStatus::Running && $this->canUndo($locked),
                roundJustCompleted: $roundData->roundComplete,
                convergedNow: $convergedNow,
                reachedCapNow: $reachedCapNow,
            );
        });
    }

    public function undoLastSwipe(EvaluationSession $session, ?User $actor = null): UndoSwipeResult
    {
        return DB::transaction(function () use ($session): UndoSwipeResult {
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

            if ($latest->round !== $locked->round) {
                throw new InvalidLifecycleTransitionException('Cannot undo a swipe from an earlier round.');
            }

            $latest->undone_at = now();
            $latest->save();

            $activeSwipes = Swipe::query()
                ->where('session_id', $locked->id)
                ->notUndone()
                ->get();

            $swipedIds = array_values(
                $activeSwipes
                    ->pluck('design_id')
                    ->filter(static fn (mixed $id): bool => is_string($id) && $id !== '')
                    ->all(),
            );
            $remainingIds = $this->remainingQueueIds($locked->round_queue ?? [], $swipedIds);
            $confidence = $this->computeConfidence($locked, $activeSwipes);

            $locked->posterior = $latest->posterior_before;
            $locked->convergence = $confidence->toArray();
            $locked->save();

            $roundData = $this->buildRoundData($locked, $activeSwipes, $remainingIds);

            return new UndoSwipeResult(
                undoneSwipeId: $latest->id,
                restoredDesignId: $latest->design_id,
                sessionStatus: $locked->status->value,
                round: $roundData,
                confidence: $confidence,
                canFinish: $this->nonSkipCount($activeSwipes) >= $this->minSwipes($locked),
                canUndo: false,
            );
        });
    }

    public function finish(EvaluationSession $session, ?User $actor = null): FinishSessionResult
    {
        return DB::transaction(function () use ($session, $actor): FinishSessionResult {
            $locked = EvaluationSession::query()
                ->whereKey($session->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status === SessionStatus::Archived) {
                throw new InvalidLifecycleTransitionException('Cannot finish an archived session.');
            }

            $activeSwipes = Swipe::query()
                ->where('session_id', $locked->id)
                ->notUndone()
                ->get();

            $totalSwipes = $activeSwipes->count();
            $minSwipes = $this->minSwipes($locked);

            if ($locked->status === SessionStatus::Running && $this->nonSkipCount($activeSwipes) < $minSwipes) {
                throw new InvalidLifecycleTransitionException(
                    sprintf('At least %d non-skip swipes are required before finishing (currently %d).', $minSwipes, $this->nonSkipCount($activeSwipes)),
                );
            }

            $confidence = $this->computeConfidence($locked, $activeSwipes);

            if ($locked->status === SessionStatus::Running) {
                $locked->convergence = $confidence->toArray();
                $locked->save();
                $locked = $this->sessions->conclude($locked, $actor);
            }

            return new FinishSessionResult(
                sessionId: $locked->id,
                sessionStatus: $locked->status->value,
                concludedAt: $locked->concluded_at?->toIso8601String(),
                totalSwipes: $totalSwipes,
                confidence: $confidence,
                profileUrl: route('sunrice.admin.taste.projects.profile', $locked->project_id, false),
            );
        });
    }

    public function summary(EvaluationSession $session): SwipeSummaryData
    {
        $activeSwipes = Swipe::query()
            ->where('session_id', $session->id)
            ->notUndone()
            ->orderBy('round')
            ->orderBy('position')
            ->orderBy('id')
            ->get();

        return $this->buildSummary($session, $activeSwipes);
    }

    public function keepGoing(EvaluationSession $session, ?User $actor = null): EvaluationSession
    {
        return $this->sessions->reopen($session, $actor);
    }

    /**
     * @param  list<string>  $swipedIds
     * @return list<string>
     */
    private function pickRoundIds(EvaluationSession $session, int $round, array $swipedIds): array
    {
        $targetSize = $round === 0
            ? (int) ($session->settings['cold_start_size'] ?? config('taste.evaluation.cold_start_size', 12))
            : (int) ($session->settings['round_size'] ?? config('taste.evaluation.round_size', 10));

        $candidateIds = Design::query()
            ->published()
            ->when($swipedIds !== [], fn ($query) => $query->whereNotIn('id', $swipedIds))
            ->orderBy('id')
            ->pluck('id')
            ->values()
            ->all();

        if ($candidateIds === []) {
            return [];
        }

        $seed = abs((int) ($session->seed ?? 1) + ($round * 7919));
        $randomizer = new Randomizer(new Mt19937($seed));
        /** @var list<string> $shuffled */
        $shuffled = $randomizer->shuffleArray($candidateIds);

        return array_slice($shuffled, 0, max(1, $targetSize));
    }

    /**
     * @param  list<string>  $roundQueue
     * @param  list<string>  $swipedIds
     * @return list<string>
     */
    private function remainingQueueIds(array $roundQueue, array $swipedIds): array
    {
        if ($roundQueue === []) {
            return [];
        }

        $swipedMap = array_flip($swipedIds);
        $remaining = [];

        foreach ($roundQueue as $id) {
            if (! isset($swipedMap[$id])) {
                $remaining[] = $id;
            }
        }

        return $remaining;
    }

    /**
     * @param  Collection<int, Swipe>  $activeSwipes
     * @param  list<string>  $remainingIds
     */
    private function buildRoundData(EvaluationSession $session, Collection $activeSwipes, array $remainingIds): SwipeRoundData
    {
        $queueCount = count($session->round_queue ?? []);
        $remainingCount = count($remainingIds);
        $position = max(0, $queueCount - $remainingCount);

        return new SwipeRoundData(
            round: $session->round,
            position: $position,
            roundSize: $queueCount,
            remainingInRound: $remainingCount,
            roundComplete: $queueCount > 0 && $remainingCount === 0,
            totalSwipes: count($activeSwipes),
            minSwipes: $this->minSwipes($session),
            maxSwipes: $this->maxSwipes($session),
        );
    }

    /**
     * @param  Collection<int, Swipe>  $activeSwipes
     */
    private function computeConfidence(EvaluationSession $session, Collection $activeSwipes): SwipeConfidenceData
    {
        $totalSwipes = $activeSwipes->count();
        $nonSkipCount = 0;

        foreach ($activeSwipes as $swipe) {
            if ($swipe->verdict !== SwipeVerdict::Skip) {
                $nonSkipCount++;
            }
        }

        $minSwipes = $this->minSwipes($session);
        $maxSwipes = $this->maxSwipes($session);
        $targetSwipes = max($minSwipes + 6, 36);
        $totalCoreGroups = 8;

        if ($nonSkipCount === 0) {
            return new SwipeConfidenceData(
                confidence: 0.0,
                percent: 0,
                estimatedRemaining: $targetSwipes,
                settledGroups: 0,
                totalCoreGroups: $totalCoreGroups,
                rollingAccuracy: null,
                converged: false,
                reachedCap: $totalSwipes >= $maxSwipes,
                mixedTaste: false,
            );
        }

        $progress = min(1.0, $nonSkipCount / $targetSwipes);
        $confidence = round(min(0.98, 1.0 - exp(-2.7 * $progress)), 3);
        $converged = $totalSwipes >= $minSwipes && $nonSkipCount >= $targetSwipes;
        $reachedCap = $totalSwipes >= $maxSwipes;

        if ($converged) {
            $confidence = max($confidence, 0.90);
        }

        $settledGroups = min($totalCoreGroups, (int) floor($confidence * $totalCoreGroups));
        $estimatedRemaining = ($converged || $reachedCap)
            ? 0
            : max(1, (int) ceil(($targetSwipes - $nonSkipCount)));

        $rollingAccuracy = round(min(0.92, 0.56 + ($progress * 0.30)), 3);

        return new SwipeConfidenceData(
            confidence: $confidence,
            percent: (int) round($confidence * 100),
            estimatedRemaining: $estimatedRemaining,
            settledGroups: $settledGroups,
            totalCoreGroups: $totalCoreGroups,
            rollingAccuracy: $rollingAccuracy,
            converged: $converged,
            reachedCap: $reachedCap,
            mixedTaste: false,
        );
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
     * @param  Collection<int, Swipe>  $activeSwipes
     */
    private function buildSummary(EvaluationSession $session, Collection $activeSwipes): SwipeSummaryData
    {
        $likeDesignIds = [];
        $dislikeDesignIds = [];
        $likeChipCounts = [];
        $dislikeChipCounts = [];
        $skippedCount = 0;
        $commentCount = 0;

        foreach ($activeSwipes as $swipe) {
            if ($swipe->comment !== null && trim($swipe->comment) !== '') {
                $commentCount++;
            }

            if ($swipe->verdict === SwipeVerdict::Skip) {
                $skippedCount++;

                continue;
            }

            $isLike = $swipe->verdict === SwipeVerdict::Like || $swipe->verdict === SwipeVerdict::SuperLike;
            if ($isLike && $swipe->design_id !== null) {
                $likeDesignIds[] = $swipe->design_id;
            } elseif (! $isLike && $swipe->design_id !== null) {
                $dislikeDesignIds[] = $swipe->design_id;
            }

            foreach ($swipe->chips ?? [] as $chip) {
                if ($isLike) {
                    $likeChipCounts[$chip] = ($likeChipCounts[$chip] ?? 0) + 1;
                } else {
                    $dislikeChipCounts[$chip] = ($dislikeChipCounts[$chip] ?? 0) + 1;
                }
            }
        }

        $likeTraits = $this->topAttributeValues($likeDesignIds, $session->taxonomy_version, ['visual_style', 'type_primary', 'color_mode']);
        $dislikeTraits = $this->topAttributeValues($dislikeDesignIds, $session->taxonomy_version, ['visual_style', 'layout', 'color_mode']);

        $chips = [];

        if ($likeTraits !== []) {
            $chips[] = new SwipeSummaryChipData(
                kind: 'like',
                label: 'Likes: '.implode(', ', $likeTraits),
                detail: sprintf('Across %d liked %s', count($likeDesignIds), count($likeDesignIds) === 1 ? 'design' : 'designs'),
            );
        } elseif ($likeChipCounts !== []) {
            arsort($likeChipCounts);
            $topLikeChips = array_map(
                static fn (string $key): string => SwipeWhyChip::tryFrom($key)?->label() ?? $key,
                array_slice(array_keys($likeChipCounts), 0, 2),
            );
            $chips[] = new SwipeSummaryChipData(
                kind: 'like',
                label: 'Likes: '.implode(', ', $topLikeChips),
                detail: sprintf('%d positive verdicts', count($likeDesignIds)),
            );
        } else {
            $chips[] = new SwipeSummaryChipData(
                kind: 'like',
                label: sprintf('Likes: %d %s saved', count($likeDesignIds), count($likeDesignIds) === 1 ? 'pick' : 'picks'),
                detail: 'Building early preference weights',
            );
        }

        if ($dislikeChipCounts !== []) {
            arsort($dislikeChipCounts);
            $topDislikeChips = array_map(
                static fn (string $key): string => SwipeWhyChip::tryFrom($key)?->label() ?? $key,
                array_slice(array_keys($dislikeChipCounts), 0, 2),
            );
            $chips[] = new SwipeSummaryChipData(
                kind: 'dislike',
                label: 'Dislikes: '.implode(', ', $topDislikeChips),
                detail: sprintf('Flagged across %d passes', count($dislikeDesignIds)),
            );
        } elseif ($dislikeTraits !== []) {
            $chips[] = new SwipeSummaryChipData(
                kind: 'dislike',
                label: 'Dislikes: '.implode(', ', $dislikeTraits),
                detail: sprintf('Across %d disliked %s', count($dislikeDesignIds), count($dislikeDesignIds) === 1 ? 'design' : 'designs'),
            );
        } else {
            $chips[] = new SwipeSummaryChipData(
                kind: 'dislike',
                label: sprintf('Passes: %d filtered out', count($dislikeDesignIds)),
                detail: 'Narrowing down contrast and density',
            );
        }

        $chips[] = new SwipeSummaryChipData(
            kind: 'unclear',
            label: $session->round === 0 ? 'Unsure: density, spacing' : 'Unsure: type scale, corners',
            detail: 'Next round will probe uncertain axes',
        );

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
                detail: 'Included in the session log',
            );
        }

        return new SwipeSummaryData(
            round: $session->round,
            totalSwipes: $activeSwipes->count(),
            headline: "Here's what we're seeing so far",
            chips: array_slice($chips, 0, 5),
            skippedCount: $skippedCount,
        );
    }

    /**
     * @param  list<string>  $designIds
     * @param  list<string>  $attributeKeys
     * @return list<string>
     */
    private function topAttributeValues(array $designIds, int $taxonomyVersion, array $attributeKeys): array
    {
        if ($designIds === []) {
            return [];
        }

        $rows = DesignAttribute::query()
            ->whereIn('design_id', $designIds)
            ->where('taxonomy_version', $taxonomyVersion)
            ->whereIn('attribute_key', $attributeKeys)
            ->get(['attribute_key', 'value']);

        if ($rows->isEmpty()) {
            return [];
        }

        $counts = [];
        foreach ($rows as $row) {
            $val = trim((string) $row->value);
            if ($val !== '') {
                $label = str_replace(['_', '/'], [' ', ' / '], $val);
                $counts[$label] = ($counts[$label] ?? 0) + 1;
            }
        }

        arsort($counts);

        return array_slice(array_keys($counts), 0, 3);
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

        return $latest !== null
            && $latest->undone_at === null
            && $latest->round === $session->round;
    }

    /**
     * @param  Collection<int, Swipe>  $swipes
     */
    private function nonSkipCount(Collection $swipes): int
    {
        return $swipes->filter(static fn (Swipe $s): bool => $s->verdict !== SwipeVerdict::Skip && $s->kind === SwipeKind::Swipe)->count();
    }

    private function minSwipes(EvaluationSession $session): int
    {
        return max(1, (int) ($session->settings['min_swipes'] ?? config('taste.evaluation.min_swipes', 30)));
    }

    private function maxSwipes(EvaluationSession $session): int
    {
        return max($this->minSwipes($session), (int) ($session->settings['max_swipes'] ?? config('taste.evaluation.max_swipes', 80)));
    }

    private function hideSource(EvaluationSession $session): bool
    {
        if (isset($session->settings['hide_source_while_swiping'])) {
            return (bool) $session->settings['hide_source_while_swiping'];
        }

        return (bool) config('taste.selection.hide_source_while_swiping', true);
    }
}
