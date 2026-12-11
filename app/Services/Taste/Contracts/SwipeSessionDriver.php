<?php

declare(strict_types=1);

namespace App\Services\Taste\Contracts;

use App\Models\Taste\EvaluationSession;
use App\Models\User;
use App\Services\Taste\Data\FinishSessionResult;
use App\Services\Taste\Data\RecordSwipeInput;
use App\Services\Taste\Data\RecordSwipeResult;
use App\Services\Taste\Data\SwipeNextResponse;
use App\Services\Taste\Data\SwipeSummaryData;
use App\Services\Taste\Data\UndoSwipeResult;

/**
 * Contract between the W10 swipe UI/endpoints and the W9 evaluate engine.
 *
 * W10 binds FakeSwipeSessionDriver by default via config('taste.selection.driver');
 * W9 implements this interface using preference-engine and binds it in production.
 */
interface SwipeSessionDriver
{
    /**
     * Fetch the next unswiped card in the current round plus up to N prefetch cards.
     * When $advance is true and the current round is complete, builds the next round queue.
     */
    public function next(EvaluationSession $session, bool $advance = false): SwipeNextResponse;

    /**
     * Record a swipe verdict (idempotent by session_id:design_id), update posterior/convergence,
     * and auto-conclude the session when convergence or max_swipes is reached.
     */
    public function recordSwipe(EvaluationSession $session, RecordSwipeInput $input, ?User $actor = null): RecordSwipeResult;

    /**
     * Revert the most recent non-undone swipe only, restoring the session posterior and queue position.
     */
    public function undoLastSwipe(EvaluationSession $session, ?User $actor = null): UndoSwipeResult;

    /**
     * Conclude the session early ("I'm done") once min_swipes has been reached.
     */
    public function finish(EvaluationSession $session, ?User $actor = null): FinishSessionResult;

    /**
     * Generate 3–5 summary chips ("Here's what we're seeing so far") for the round-break interstitial.
     */
    public function summary(EvaluationSession $session): SwipeSummaryData;

    /**
     * Reopen a concluded session ("Keep going") and ensure a fresh round is queued.
     */
    public function keepGoing(EvaluationSession $session, ?User $actor = null): EvaluationSession;
}
