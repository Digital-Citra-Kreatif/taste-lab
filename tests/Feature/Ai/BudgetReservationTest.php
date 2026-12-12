<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use TasteLab\Ai\Budgets\BudgetGuard;
use TasteLab\Ai\Exceptions\BudgetExceededException;
use TasteLab\Ai\Jobs\ResumeBudgetPausedJob;
use TasteLab\Ai\Models\AiCall;
use TasteLab\Ai\Models\BudgetPause;
use TasteLab\Ai\Models\BudgetReservation;

final class BudgetPauseFakeJob implements ShouldQueue
{
    use Dispatchable, Queueable;

    public int $tries = 3;

    public bool $deleted = false;

    public bool $released = false;

    public function __construct(public string $designId = 'design-123') {}

    public function handle(): void {}

    public function delete(): void
    {
        $this->deleted = true;
    }

    public function release(int $delay = 0): void
    {
        $this->released = true;
    }
}

it('reserves estimated spend atomically so parallel near-cap reservations cannot all pass', function (): void {
    Notification::fake();
    config([
        'taste.budgets.global_daily_usd' => 1.00,
        'taste.budgets.estimate_usd' => 0.60,
    ]);

    $guard = app(BudgetGuard::class);

    $first = $guard->reserve('profile_write');
    expect($first)->not->toBeNull();

    // Unsettled reservation already counts against the cap.
    expect(fn () => $guard->reserve('profile_write'))
        ->toThrow(BudgetExceededException::class);

    // Settling frees the reservation; logged actuals then govern the cap.
    $guard->settle($first, 0.10);
    AiCall::query()->create([
        'task' => 'profile_write',
        'scope' => 'evaluation',
        'tier' => 'profile',
        'provider' => 'openrouter',
        'model' => 'm',
        'attempt' => 1,
        'success' => true,
        'cost_usd' => 0.10,
        'latency_ms' => 10,
    ]);

    $second = $guard->reserve('profile_write');
    expect($second)->not->toBeNull()
        ->and(BudgetReservation::query()->whereKey($first)->first()?->state)->toBe(BudgetReservation::STATE_SETTLED)
        ->and((float) BudgetReservation::query()->whereKey($first)->first()?->actual_usd)->toBe(0.10);
});

it('counts pending reservations in assertWithinBudget and releases them cleanly', function (): void {
    Notification::fake();
    config([
        'taste.budgets.global_daily_usd' => 1.00,
        'taste.budgets.estimate_usd' => 0.25,
    ]);

    AiCall::query()->create([
        'task' => 'profile_write',
        'scope' => 'evaluation',
        'tier' => 'profile',
        'provider' => 'openrouter',
        'model' => 'm',
        'attempt' => 1,
        'success' => true,
        'cost_usd' => 0.80,
        'latency_ms' => 10,
    ]);

    $guard = app(BudgetGuard::class);

    // 0.80 logged + 0.25 estimate would breach the $1 cap.
    expect(fn () => $guard->reserve('profile_write'))
        ->toThrow(BudgetExceededException::class);

    $guard->assertWithinBudget('evaluation');

    $reservation = $guard->reserve('profile_write', null, 0.10);
    expect($reservation)->not->toBeNull();

    $guard->releaseReservation($reservation);

    expect(BudgetReservation::query()->whereKey($reservation)->first()?->state)
        ->toBe(BudgetReservation::STATE_RELEASED)
        ->and($guard->pendingReservedUsd())->toBe(0.0);
});

it('ignores expired pending reservations', function (): void {
    Notification::fake();
    config(['taste.budgets.global_daily_usd' => 1.00]);

    BudgetReservation::query()->create([
        'scope' => 'evaluation',
        'estimated_usd' => 5.00,
        'state' => BudgetReservation::STATE_PENDING,
        'expires_at' => now()->subMinute(),
    ]);

    $guard = app(BudgetGuard::class);

    $guard->assertWithinBudget('evaluation');

    expect($guard->pendingReservedUsd())->toBe(0.0);
});

it('pauses queued jobs resumably without burning attempts', function (): void {
    Notification::fake();
    config([
        'taste.budgets.curation_monthly_usd' => 1.00,
        'queue.default' => 'database',
    ]);

    $admin = User::factory()->create();
    $admin->assignRole('admin');

    AiCall::query()->create([
        'task' => 'describe',
        'scope' => 'curation',
        'tier' => 'cheap',
        'provider' => 'meta',
        'model' => 'm',
        'attempt' => 1,
        'success' => true,
        'cost_usd' => 1.25,
        'latency_ms' => 50,
    ]);

    $job = new BudgetPauseFakeJob('design-123');

    $guard = app(BudgetGuard::class);
    $allowed = $guard->pauseIfExceeded($job, 'curation', null, 900);

    expect($allowed)->toBeFalse()
        ->and($job->deleted)->toBeTrue()
        ->and($job->released)->toBeFalse();

    $pause = BudgetPause::query()->latest('created_at')->first();

    expect($pause)->not->toBeNull()
        ->and($pause->state)->toBe(BudgetPause::STATE_PAUSED)
        ->and($pause->job_class)->toBe(BudgetPauseFakeJob::class)
        ->and($pause->retry_at->isFuture())->toBeTrue();

    // The resume job is queued with a delay; the original row is gone but a
    // fresh attempts=0 payload will be dispatched at the deadline.
    expect(DB::table('jobs')->where('queue', 'default')->count())->toBe(1);

    $resumeRow = DB::table('jobs')->first();
    $payload = json_decode((string) $resumeRow->payload, true);
    expect($payload['displayName'] ?? null)->toBe(ResumeBudgetPausedJob::class);

    // Resuming re-dispatches the original job fresh.
    Queue::fake();
    $pause->forceFill(['retry_at' => now()->subMinute()])->save();
    (new ResumeBudgetPausedJob($pause->id, $pause->payload))->handle();

    Queue::assertPushed(BudgetPauseFakeJob::class);
    expect($pause->fresh()?->state)->toBe(BudgetPause::STATE_RESUMED);
});
