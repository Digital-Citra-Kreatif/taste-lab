<?php

declare(strict_types=1);

use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;
use TasteLab\Ai\Models\AiCall;
use TasteLab\Settings\TasteSettings;

function makeAdminUser(): User
{
    $user = User::query()->create([
        'name' => 'Admin',
        'email' => fake()->unique()->safeEmail(),
        'password' => 'StrongPass#2026!',
    ]);
    $user->assignRole('admin');

    return $user;
}

it('renders AI usage breakdowns by task, tier, model, day and project', function (): void {
    $admin = makeAdminUser();

    AiCall::query()->create([
        'task' => 'describe',
        'scope' => 'curation',
        'tier' => 'cheap',
        'provider' => 'meta',
        'model' => 'muse-ember-1.1',
        'attempt' => 1,
        'success' => true,
        'input_tokens' => 100,
        'output_tokens' => 40,
        'cost_usd' => 0.012,
        'latency_ms' => 210,
    ]);

    AiCall::query()->create([
        'task' => 'create_direction',
        'scope' => 'create',
        'tier' => 'create',
        'provider' => 'openrouter',
        'model' => 'anthropic/claude-opus-5.5',
        'attempt' => 1,
        'success' => true,
        'input_tokens' => 500,
        'output_tokens' => 1000,
        'cost_usd' => 0.25,
        'latency_ms' => 1200,
        'project_id' => 'proj-42',
    ]);

    $this->actingAs($admin)
        ->get('/admin/taste/ai/usage')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Taste/Ai/Usage', false)
            ->has('days', 30)
            ->where('monthSummary.calls', 2)
            ->has('byTask', 2)
            ->has('byTier', 2)
            ->has('byModel', 2)
            ->has('byProject', 1)
            ->where('byProject.0.name', 'proj-42')
        );
});

it('filters the AI call log and returns call detail JSON', function (): void {
    $admin = makeAdminUser();

    $callA = AiCall::query()->create([
        'task' => 'describe',
        'scope' => 'curation',
        'tier' => 'cheap',
        'provider' => 'meta',
        'model' => 'muse-ember-1.1',
        'attempt' => 1,
        'success' => true,
        'input_tokens' => 10,
        'output_tokens' => 20,
        'cost_usd' => 0.001,
        'latency_ms' => 100,
    ]);

    AiCall::query()->create([
        'task' => 'tag',
        'scope' => 'curation',
        'tier' => 'decisions',
        'provider' => 'openrouter',
        'model' => 'typesafe/jev-1.14',
        'attempt' => 1,
        'success' => false,
        'status_code' => 503,
        'error_message' => 'Upstream down',
        'latency_ms' => 500,
    ]);

    $this->actingAs($admin)
        ->get('/admin/taste/ai/calls?tier=decisions&status=failed')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Taste/Ai/Calls', false)
            ->where('calls.total', 1)
            ->where('calls.data.0.task', 'tag')
            ->where('calls.data.0.success', false)
        );

    $this->actingAs($admin)
        ->getJson("/admin/taste/ai/calls/{$callA->id}")
        ->assertOk()
        ->assertJsonPath('id', $callA->id)
        ->assertJsonPath('model', 'muse-ember-1.1');
});

it('saves DB-backed Taste Lab tier and budget settings and overrides runtime config', function (): void {
    $admin = makeAdminUser();

    $defaults = TasteSettings::configDefaults();

    $payload = [
        ...$defaults,
        'cheap_provider' => 'openrouter',
        'cheap_model' => 'meta/muse-ember',
        'cheap_fallbacks' => "openrouter:meta/muse-ember-1.1:free\nmeta:muse-ember-1.1",
        'budget_global_daily_usd' => 35.50,
        'budget_curation_monthly_usd' => 75.00,
        'budget_project_create_usd' => 15.00,
        'ai_store_prompts' => true,
    ];

    $this->actingAs($admin)
        ->put('/admin/settings/taste', $payload)
        ->assertRedirect();

    expect(config('taste.tiers.cheap.provider'))->toBe('openrouter')
        ->and(config('taste.tiers.cheap.model'))->toBe('meta/muse-ember')
        ->and(config('taste.tiers.cheap.fallbacks'))->toBe([
            ['provider' => 'openrouter', 'model' => 'meta/muse-ember-1.1:free'],
            ['provider' => 'meta', 'model' => 'muse-ember-1.1'],
        ])
        ->and(config('taste.budgets.global_daily_usd'))->toBe(35.5)
        ->and(config('taste.budgets.curation_monthly_usd'))->toBe(75.0)
        ->and(config('taste.budgets.project_create_usd'))->toBe(15.0)
        ->and(config('taste.ai.store_prompts'))->toBeTrue();
});
