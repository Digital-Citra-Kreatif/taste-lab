<?php

declare(strict_types=1);

namespace TasteLab\Ai\Jobs\Middleware;

use Closure;
use TasteLab\Ai\Budgets\BudgetGuard;

/**
 * Laravel queue job middleware that pauses AI jobs when a budget cap is
 * reached and notifies admins (SPEC §11.4). Paused jobs get a resumable
 * state with a retry deadline and are re-dispatched fresh, so pausing
 * does not burn their attempts.
 */
final readonly class EnforceAiBudget
{
    public function __construct(
        private string $scopeOrTask,
        private ?string $projectId = null,
        private ?int $delaySeconds = null,
    ) {}

    public function handle(object $job, Closure $next): void
    {
        $guard = app(BudgetGuard::class);

        if (! $guard->pauseIfExceeded($job, $this->scopeOrTask, $this->projectId, $this->delaySeconds)) {
            return;
        }

        $next($job);
    }
}
