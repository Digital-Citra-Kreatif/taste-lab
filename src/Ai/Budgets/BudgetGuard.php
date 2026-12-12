<?php

declare(strict_types=1);

namespace TasteLab\Ai\Budgets;

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;
use TasteLab\Admin\Permissions;
use TasteLab\Ai\Exceptions\BudgetExceededException;
use TasteLab\Ai\Jobs\ResumeBudgetPausedJob;
use TasteLab\Ai\Logging\AiCallLogger;
use TasteLab\Ai\Models\AiCall;
use TasteLab\Ai\Models\BudgetPause;
use TasteLab\Ai\Models\BudgetReservation;
use TasteLab\Ai\Notifications\BudgetExceededNotification;
use Throwable;

/**
 * Enforces SPEC §11.4 AI spend budgets (global daily, curation monthly, per-project create).
 *
 * Spend is reserved atomically before a call ({@see reserve()} under a lock,
 * settled with actuals afterwards via {@see settle()}) so concurrent jobs
 * near a cap cannot all pass before their costs land in taste_ai_calls.
 * Pending (unexpired, unsettled) reservations count against the caps.
 *
 * Queued jobs use {@see pauseIfExceeded()} (via EnforceAiBudget middleware):
 * a paused job is stored with a retry deadline and re-dispatched fresh by
 * ResumeBudgetPausedJob, so pausing never burns its attempts.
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

        $this->assertCaps($this->normalizeScope($scopeOrTask), $projectId, null);
    }

    /**
     * Atomically reserve estimated spend before an AI call. Throws when the
     * reservation would breach a cap. Returns the reservation id to settle
     * afterwards, or null when reservations are unavailable/disabled (the
     * settled caps check still ran where possible).
     *
     * @throws BudgetExceededException
     */
    public function reserve(string $scopeOrTask, ?string $projectId = null, ?float $estimatedUsd = null): ?string
    {
        if (! $this->tableReady() || ! $this->reservationsReady()) {
            return null;
        }

        $scope = $this->normalizeScope($scopeOrTask);
        $estimate = $estimatedUsd ?? (float) config('taste.budgets.estimate_usd', 0.25);

        if ($estimate <= 0.0) {
            return null;
        }

        $ttlMinutes = max(1, (int) config('taste.budgets.reservation_ttl_minutes', 30));

        try {
            $lock = Cache::lock('taste:budget:reserve', 10);

            return $lock->block(5, function () use ($scope, $projectId, $estimate, $ttlMinutes): string {
                return DB::transaction(function () use ($scope, $projectId, $estimate, $ttlMinutes): string {
                    $this->assertCaps($scope, $projectId, $estimate);

                    $reservation = BudgetReservation::query()->create([
                        'scope' => $scope,
                        'project_id' => $projectId,
                        'estimated_usd' => $estimate,
                        'state' => BudgetReservation::STATE_PENDING,
                        'expires_at' => now()->addMinutes($ttlMinutes),
                    ]);

                    return $reservation->id;
                });
            });
        } catch (BudgetExceededException $e) {
            throw $e;
        } catch (Throwable) {
            // Lock/cache unavailable: degrade to the plain caps check rather
            // than blocking the AI call outright.
            $this->assertCaps($scope, $projectId, null);

            return null;
        }
    }

    /**
     * Settle a reservation with the actual spend incurred by the call.
     */
    public function settle(?string $reservationId, ?float $actualUsd, ?string $aiCallId = null): void
    {
        if ($reservationId === null || ! $this->reservationsReady()) {
            return;
        }

        try {
            BudgetReservation::query()
                ->whereKey($reservationId)
                ->where('state', BudgetReservation::STATE_PENDING)
                ->update([
                    'state' => BudgetReservation::STATE_SETTLED,
                    'actual_usd' => $actualUsd ?? 0.0,
                    'ai_call_id' => $aiCallId,
                ]);
        } catch (Throwable) {
            // Settlement is best-effort telemetry; the ai_calls ledger is authoritative.
        }
    }

    /**
     * Release a reservation without settling (call failed before spend).
     */
    public function releaseReservation(?string $reservationId): void
    {
        if ($reservationId === null || ! $this->reservationsReady()) {
            return;
        }

        try {
            BudgetReservation::query()
                ->whereKey($reservationId)
                ->where('state', BudgetReservation::STATE_PENDING)
                ->update(['state' => BudgetReservation::STATE_RELEASED]);
        } catch (Throwable) {
            // Best-effort; pending reservations expire on their own deadline.
        }
    }

    /**
     * Check budget for a queued job; if a cap is hit, pause the job with a
     * resumable state and retry deadline instead of releasing it (releasing
     * burns attempts). Returns true when the job may run.
     *
     * @param  object{release: callable(int): mixed}|object  $job
     */
    public function pauseIfExceeded(object $job, string $scopeOrTask, ?string $projectId = null, ?int $delaySeconds = null): bool
    {
        try {
            $this->assertWithinBudget($scopeOrTask, $projectId);

            return true;
        } catch (BudgetExceededException $exception) {
            $delay = $delaySeconds ?? $this->recommendedDelaySeconds($exception);
            $retryAt = now()->addSeconds($delay);

            $payload = null;
            try {
                $payload = serialize($job);
            } catch (Throwable) {
                $payload = null;
            }

            $pause = null;

            if ($payload !== null && $this->pausesReady()) {
                try {
                    $pause = BudgetPause::query()->create([
                        'scope' => $this->normalizeScope($scopeOrTask),
                        'project_id' => $projectId,
                        'job_class' => $job::class,
                        'payload' => $payload,
                        'retry_at' => $retryAt,
                        'state' => BudgetPause::STATE_PAUSED,
                    ]);
                } catch (Throwable) {
                    $pause = null;
                }
            }

            if ($payload !== null && $pause !== null && method_exists($job, 'delete')) {
                try {
                    // Schedule the resume first, then delete the current
                    // attempt: the fresh re-dispatch resets attempts, so a
                    // long pause cannot exhaust the job's tries.
                    ResumeBudgetPausedJob::dispatch($pause->id, $payload)->delay($retryAt);
                    $job->delete();

                    return false;
                } catch (Throwable) {
                    // Fall through to release semantics below.
                }
            }

            if (method_exists($job, 'release')) {
                $job->release($delay);
            }

            return false;
        }
    }

    /**
     * @deprecated Use pauseIfExceeded(); kept for backwards compatibility.
     *             Pausing is now resumable and does not burn job attempts.
     *
     * @param  object{release: callable(int): mixed}|object  $job
     */
    public function releaseIfExceeded(object $job, string $scopeOrTask, ?string $projectId = null, ?int $delaySeconds = null): bool
    {
        return $this->pauseIfExceeded($job, $scopeOrTask, $projectId, $delaySeconds);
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
        $logged = (float) AiCall::query()
            ->where('created_at', '>=', now()->startOfDay())
            ->sum('cost_usd');

        return $logged + $this->pendingReservedUsd(
            since: now()->startOfDay(),
            scope: null,
            projectId: null,
        );
    }

    public function curationMonthlySpendUsd(): float
    {
        $logged = (float) AiCall::query()
            ->curation()
            ->where('created_at', '>=', now()->startOfMonth())
            ->sum('cost_usd');

        return $logged + $this->pendingReservedUsd(
            since: now()->startOfMonth(),
            scope: AiCall::SCOPE_CURATION,
            projectId: null,
        );
    }

    public function projectCreateSpendUsd(string $projectId): float
    {
        $logged = (float) AiCall::query()
            ->createEngine()
            ->where('project_id', $projectId)
            ->sum('cost_usd');

        return $logged + $this->pendingReservedUsd(
            since: null,
            scope: AiCall::SCOPE_CREATE,
            projectId: $projectId,
        );
    }

    /**
     * Estimated spend held by pending (unexpired) reservations in a window.
     */
    public function pendingReservedUsd(?Carbon $since = null, ?string $scope = null, ?string $projectId = null): float
    {
        if (! $this->reservationsReady()) {
            return 0.0;
        }

        try {
            $query = BudgetReservation::query()
                ->where('state', BudgetReservation::STATE_PENDING)
                ->where(static function ($q): void {
                    $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
                });

            if ($since !== null) {
                $query->where('created_at', '>=', $since);
            }

            if ($scope !== null) {
                $query->where('scope', $scope);
            }

            if ($projectId !== null) {
                $query->where('project_id', $projectId);
            }

            return (float) $query->sum('estimated_usd');
        } catch (Throwable) {
            return 0.0;
        }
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

    /**
     * @throws BudgetExceededException
     */
    private function assertCaps(string $scope, ?string $projectId, ?float $estimateUsd): void
    {
        $dailyCap = $this->cap('taste.budgets.global_daily_usd');
        if ($dailyCap !== null) {
            $dailySpent = $this->globalDailySpendUsd();
            if ($dailySpent >= $dailyCap || ($estimateUsd !== null && $dailySpent + $estimateUsd > $dailyCap)) {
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
                if ($curationSpent >= $curationCap || ($estimateUsd !== null && $curationSpent + $estimateUsd > $curationCap)) {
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
                if ($projectSpent >= $projectCap || ($estimateUsd !== null && $projectSpent + $estimateUsd > $projectCap)) {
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
        } catch (Throwable) {
            return false;
        }
    }

    private function reservationsReady(): bool
    {
        try {
            return Schema::hasTable('taste_budget_reservations');
        } catch (Throwable) {
            return false;
        }
    }

    private function pausesReady(): bool
    {
        try {
            return Schema::hasTable('taste_budget_pauses');
        } catch (Throwable) {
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
