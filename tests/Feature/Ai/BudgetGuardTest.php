<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\Notification;
use TasteLab\Ai\Budgets\BudgetGuard;
use TasteLab\Ai\Exceptions\BudgetExceededException;
use TasteLab\Ai\Jobs\Middleware\EnforceAiBudget;
use TasteLab\Ai\Models\AiCall;
use TasteLab\Ai\Notifications\BudgetExceededNotification;

function makeBudgetUser(string $role): User
{
    $user = User::query()->create([
        'name' => ucfirst($role),
        'email' => fake()->unique()->safeEmail(),
        'password' => 'StrongPass#2026!',
    ]);
    $user->assignRole($role);

    return $user;
}

it('enforces the global daily cap and sends a database notification to admins only', function (): void {
    config(['taste.budgets.global_daily_usd' => 1.00]);

    $admin = makeBudgetUser('admin');
    $designer = makeBudgetUser('designer');

    AiCall::query()->create([
        'task' => 'profile_write',
        'scope' => 'evaluation',
        'tier' => 'profile',
        'provider' => 'openrouter',
        'model' => 'anthropic/claude-sonnet-5.5',
        'attempt' => 1,
        'success' => true,
        'cost_usd' => 1.05,
        'latency_ms' => 100,
    ]);

    expect(fn () => app(BudgetGuard::class)->assertWithinBudget('evaluation'))
        ->toThrow(BudgetExceededException::class);

    expect($admin->fresh()?->notifications)->toHaveCount(1)
        ->and($admin->fresh()?->notifications->first()?->data['budget_type'])->toBe(BudgetExceededException::BUDGET_GLOBAL_DAILY)
        ->and($designer->fresh()?->notifications)->toHaveCount(0);
});

it('enforces the monthly curation cap without blocking unrelated scopes', function (): void {
    config([
        'taste.budgets.global_daily_usd' => 100.00,
        'taste.budgets.curation_monthly_usd' => 5.00,
    ]);

    makeBudgetUser('admin');

    AiCall::query()->create([
        'task' => 'describe',
        'scope' => 'curation',
        'tier' => 'cheap',
        'provider' => 'meta',
        'model' => 'muse-ember-1.1',
        'attempt' => 1,
        'success' => true,
        'cost_usd' => 5.10,
        'latency_ms' => 100,
    ]);

    $guard = app(BudgetGuard::class);

    // Unrelated evaluation task still passes
    $guard->assertWithinBudget('profile_write');

    // Curation task trips monthly curation cap
    expect(fn () => $guard->assertWithinBudget('tag'))
        ->toThrow(BudgetExceededException::class);
});

it('enforces the per-project Create cap independently per project', function (): void {
    Notification::fake();

    config([
        'taste.budgets.global_daily_usd' => 100.00,
        'taste.budgets.project_create_usd' => 2.50,
    ]);

    $admin = makeBudgetUser('admin');

    AiCall::query()->create([
        'task' => 'create_direction',
        'scope' => 'create',
        'tier' => 'create',
        'provider' => 'openrouter',
        'model' => 'anthropic/claude-opus-5.5',
        'attempt' => 1,
        'success' => true,
        'cost_usd' => 2.60,
        'latency_ms' => 400,
        'project_id' => 'proj-A',
    ]);

    $guard = app(BudgetGuard::class);

    // Project B is unaffected
    $guard->assertWithinBudget('create_direction', 'proj-B');

    // Project A is blocked
    expect(fn () => $guard->assertWithinBudget('create_direction', 'proj-A'))
        ->toThrow(BudgetExceededException::class);

    Notification::assertSentTo($admin, BudgetExceededNotification::class);
});

it('pauses queued jobs by releasing with delay when budget cap is hit', function (): void {
    Notification::fake();
    config(['taste.budgets.curation_monthly_usd' => 1.00]);

    AiCall::query()->create([
        'task' => 'describe',
        'scope' => 'curation',
        'tier' => 'cheap',
        'provider' => 'meta',
        'model' => 'muse-ember-1.1',
        'attempt' => 1,
        'success' => true,
        'cost_usd' => 1.25,
        'latency_ms' => 50,
    ]);

    $job = new class
    {
        public ?int $releasedDelay = null;

        public function release(int $delay = 0): void
        {
            $this->releasedDelay = $delay;
        }
    };

    $ran = false;
    $middleware = new EnforceAiBudget('curation', delaySeconds: 900);
    $middleware->handle($job, function () use (&$ran): void {
        $ran = true;
    });

    expect($ran)->toBeFalse()
        ->and($job->releasedDelay)->toBe(900);
});
