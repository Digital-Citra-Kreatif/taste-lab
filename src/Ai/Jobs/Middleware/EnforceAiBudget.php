<?php

declare(strict_types=1);

namespace TasteLab\Ai\Jobs\Middleware;

use Closure;
use TasteLab\Ai\Budgets\BudgetGuard;

/**
 * Laravel queue job middleware that pauses (releases with delay) AI jobs
 * when a budget cap is reached and notifies admins (SPEC §11.4).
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

        if (! $guard->releaseIfExceeded($job, $this->scopeOrTask, $this->projectId, $this->delaySeconds)) {
            return;
        }

        $next($job);
    }
}
