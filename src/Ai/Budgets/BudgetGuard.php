<?php

declare(strict_types=1);

namespace TasteLab\Ai\Budgets;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;
use TasteLab\Admin\Permissions;
use TasteLab\Ai\Exceptions\BudgetExceededException;
use TasteLab\Ai\Logging\AiCallLogger;
use TasteLab\Ai\Models\AiCall;
use TasteLab\Ai\Notifications\BudgetExceededNotification;

/**
 * Enforces SPEC §11.4 AI spend budgets (global daily, curation monthly, per-project create).
 * Callers use assertWithinBudget() before queuing/running jobs, or EnforceAiBudget middleware
 * to pause queued jobs when a cap is hit.
 */
final class BudgetGuard
{
    /**
     * Assert that running a task in the given scope/task (and optional project) will not exceed caps.
     *
     * @throws BudgetExceededException
     */
    public function assertWithinBudget(string $scopeOrTask, ?string $projectId = null): void
    {
        if (! $this->tableReady()) {
            return;
        }

        $scope = $this->normalizeScope($scopeOrTask);

        $dailyCap = $this->cap('taste.budgets.global_daily_usd');
        if ($dailyCap !== null) {
            $dailySpent = $this->globalDailySpendUsd();
            if ($dailySpent >= $dailyCap) {
                $this->trip(new BudgetExceededException(
                    budgetType: BudgetExceededException::BUDGET_GLOBAL_DAILY,
                    spentUsd: $dailySpent,
                    capUsd: $dailyCap,
                ));
            }
        }

        if ($scope === AiCall::SCOPE_CURATION) {
            $curationCap = $this->cap('taste.budgets.curation_monthly_usd');
            if ($curationCap !== null) {
                $curationSpent = $this->curationMonthlySpendUsd();
                if ($curationSpent >= $curationCap) {
                    $this->trip(new BudgetExceededException(
                        budgetType: BudgetExceededException::BUDGET_CURATION_MONTHLY,
                        spentUsd: $curationSpent,
                        capUsd: $curationCap,
                    ));
                }
            }
        }

        if ($scope === AiCall::SCOPE_CREATE && $projectId !== null && $projectId !== '') {
            $projectCap = $this->cap('taste.budgets.project_create_usd');
            if ($projectCap !== null) {
                $projectSpent = $this->projectCreateSpendUsd($projectId);
                if ($projectSpent >= $projectCap) {
                    $this->trip(new BudgetExceededException(
                        budgetType: BudgetExceededException::BUDGET_PROJECT_CREATE,
                        spentUsd: $projectSpent,
                        capUsd: $projectCap,
                        projectId: $projectId,
                    ));
                }
            }
        }
    }

    /**
     * Check budget for a queued job; if a cap is hit, release the job with a delay and return false.
     *
     * @param  object{release: callable(int): mixed}|object  $job
     */
    public function releaseIfExceeded(object $job, string $scopeOrTask, ?string $projectId = null, ?int $delaySeconds = null): bool
    {
        try {
            $this->assertWithinBudget($scopeOrTask, $projectId);

            return true;
        } catch (BudgetExceededException $exception) {
            if (method_exists($job, 'release')) {
                $job->release($delaySeconds ?? $this->recommendedDelaySeconds($exception));
            }

            return false;
        }
    }

    public function recommendedDelaySeconds(BudgetExceededException $exception): int
    {
        return match ($exception->budgetType) {
            BudgetExceededException::BUDGET_GLOBAL_DAILY => max(60, (int) now()->diffInSeconds(now()->copy()->endOfDay()->addMinute())),
            BudgetExceededException::BUDGET_CURATION_MONTHLY => max(60, (int) now()->diffInSeconds(now()->copy()->endOfMonth()->addMinute())),
            default => 3600,
        };
    }

    public function globalDailySpendUsd(): float
    {
        return (float) AiCall::query()
            ->where('created_at', '>=', now()->startOfDay())
            ->sum('cost_usd');
    }

    public function curationMonthlySpendUsd(): float
    {
        return (float) AiCall::query()
            ->curation()
            ->where('created_at', '>=', now()->startOfMonth())
            ->sum('cost_usd');
    }

    public function projectCreateSpendUsd(string $projectId): float
    {
        return (float) AiCall::query()
            ->createEngine()
            ->where('project_id', $projectId)
            ->sum('cost_usd');
    }

    /**
     * @return array{
     *     global_daily: array{spent_usd: float, cap_usd: float|null},
     *     curation_monthly: array{spent_usd: float, cap_usd: float|null},
     *     project_create_cap_usd: float|null
     * }
     */
    public function summary(): array
    {
        return [
            'global_daily' => [
                'spent_usd' => $this->globalDailySpendUsd(),
                'cap_usd' => $this->cap('taste.budgets.global_daily_usd'),
            ],
            'curation_monthly' => [
                'spent_usd' => $this->curationMonthlySpendUsd(),
                'cap_usd' => $this->cap('taste.budgets.curation_monthly_usd'),
            ],
            'project_create_cap_usd' => $this->cap('taste.budgets.project_create_usd'),
        ];
    }

    private function normalizeScope(string $scopeOrTask): string
    {
        if (in_array($scopeOrTask, [
            AiCall::SCOPE_CURATION,
            AiCall::SCOPE_CREATE,
            AiCall::SCOPE_EVALUATION,
            AiCall::SCOPE_OTHER,
        ], true)) {
            return $scopeOrTask;
        }

        return AiCallLogger::resolveScope($scopeOrTask);
    }

    private function cap(string $configKey): ?float
    {
        $value = config($configKey);

        if ($value === null || $value === '') {
            return null;
        }

        return is_numeric($value) ? (float) $value : null;
    }

    private function tableReady(): bool
    {
        try {
            return Schema::hasTable('taste_ai_calls');
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Notify admins once per breach window, then throw the typed exception.
     *
     * @throws BudgetExceededException
     */
    private function trip(BudgetExceededException $exception): never
    {
        $this->notifyAdmins($exception);

        throw $exception;
    }

    private function notifyAdmins(BudgetExceededException $exception): void
    {
        $period = match ($exception->budgetType) {
            BudgetExceededException::BUDGET_GLOBAL_DAILY => now()->toDateString(),
            BudgetExceededException::BUDGET_CURATION_MONTHLY => now()->format('Y-m'),
            default => $exception->projectId ?? 'global',
        };

        $dedupeKey = sprintf(
            'taste:budget-notified:%s:%s:%.2f',
            $exception->budgetType,
            $period,
            $exception->capUsd,
        );

        $ttl = match ($exception->budgetType) {
            BudgetExceededException::BUDGET_GLOBAL_DAILY => now()->endOfDay()->addMinute(),
            BudgetExceededException::BUDGET_CURATION_MONTHLY => now()->endOfMonth()->addMinute(),
            default => now()->addHour(),
        };

        if (! Cache::add($dedupeKey, true, $ttl)) {
            return;
        }

        try {
            $admins = User::query()->permission(Permissions::SETTINGS_MANAGE)->get();
        } catch (PermissionDoesNotExist) {
            return;
        }

        if ($admins->isEmpty()) {
            return;
        }

        Notification::send($admins, BudgetExceededNotification::fromException($exception));
    }
}
