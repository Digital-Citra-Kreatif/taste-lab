<?php

declare(strict_types=1);

namespace TasteLab\Ai\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use TasteLab\Ai\Models\BudgetPause;
use Throwable;

/**
 * Re-dispatches a budget-paused job (see BudgetGuard::pauseIfExceeded) once
 * its retry deadline has passed. The original job is dispatched fresh, so
 * pausing never burns its attempts. Unlimited tries: it only defers itself
 * until the deadline, then hands off exactly once.
 */
final class ResumeBudgetPausedJob implements ShouldQueue
{
    use InteractsWithQueue, Queueable;

    public int $tries = 0;

    public function __construct(
        public ?string $pauseId,
        public string $payload,
    ) {}

    public function handle(): void
    {
        $pause = $this->pauseId !== null ? BudgetPause::query()->find($this->pauseId) : null;

        if ($pause !== null && $pause->retry_at->isFuture()) {
            $this->release(max(1, (int) now()->diffInSeconds($pause->retry_at)));

            return;
        }

        try {
            $job = @unserialize($this->payload);
        } catch (Throwable) {
            $job = false;
        }

        if (! is_object($job)) {
            if ($pause !== null) {
                $pause->forceFill(['state' => BudgetPause::STATE_FAILED])->save();
            }

            return;
        }

        if ($pause !== null) {
            $pause->forceFill(['state' => BudgetPause::STATE_RESUMED])->save();
        }

        dispatch($job);
    }
}
