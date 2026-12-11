<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Http;
use TasteLab\Ai\Models\AiCall;
use TasteLab\Ai\Support\AiCache;
use TasteLab\Ai\Tiers\TierClient;

beforeEach(function (): void {
    config([
        'taste.providers.meta.key' => 'meta-test-key',
        'taste.providers.meta.url' => 'https://api.meta.test/v1',
    ]);
});

it('stores prompt and response bodies only when taste.ai.store_prompts is enabled and redacts secrets', function (): void {
    Http::fake([
        '*' => Http::response([
            'model' => 'muse-ember-1.1',
            'choices' => [['message' => ['role' => 'assistant', 'content' => 'Done.'], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5],
        ], 200),
    ]);

    config(['taste.ai.store_prompts' => false]);
    app(TierClient::class)->run('cheap', 'describe', 'Prompt without storage');

    config(['taste.ai.store_prompts' => true]);
    app(TierClient::class)->run('cheap', 'describe', 'Secret Bearer abc12345 and data:image/png;base64,AAAA');

    $rows = AiCall::query()->orderBy('created_at')->get();
    expect($rows)->toHaveCount(2)
        ->and($rows[0]->prompt_body)->toBeNull()
        ->and($rows[0]->response_body)->toBeNull()
        ->and($rows[1]->prompt_body)->toContain('Bearer [REDACTED]')
        ->and($rows[1]->prompt_body)->toContain('[base64-image]')
        ->and($rows[1]->response_body)->toBe('Done.');
});

it('prunes prompt bodies older than retention days while preserving call telemetry', function (): void {
    $old = AiCall::query()->create([
        'task' => 'describe',
        'scope' => 'curation',
        'tier' => 'cheap',
        'provider' => 'meta',
        'model' => 'muse-ember-1.1',
        'attempt' => 1,
        'success' => true,
        'input_tokens' => 100,
        'output_tokens' => 20,
        'cost_usd' => 0.005,
        'latency_ms' => 120,
        'prompt_body' => 'Old prompt',
        'response_body' => 'Old response',
    ]);
    AiCall::query()->whereKey($old->id)->update(['created_at' => now()->subDays(15)]);

    $recent = AiCall::query()->create([
        'task' => 'describe',
        'scope' => 'curation',
        'tier' => 'cheap',
        'provider' => 'meta',
        'model' => 'muse-ember-1.1',
        'attempt' => 1,
        'success' => true,
        'input_tokens' => 100,
        'output_tokens' => 20,
        'cost_usd' => 0.005,
        'latency_ms' => 110,
        'prompt_body' => 'Recent prompt',
        'response_body' => 'Recent response',
    ]);
    AiCall::query()->whereKey($recent->id)->update(['created_at' => now()->subDays(3)]);

    $this->artisan('taste:ai:prune-prompts')->assertExitCode(0);

    $old->refresh();
    $recent->refresh();

    expect($old->prompt_body)->toBeNull()
        ->and($old->response_body)->toBeNull()
        ->and($old->cost_usd)->toBe(0.005)
        ->and($recent->prompt_body)->toBe('Recent prompt')
        ->and($recent->response_body)->toBe('Recent response');
});

it('registers the prompt pruning command on the daily schedule', function (): void {
    $events = app(Schedule::class)->events();
    $commands = array_map(static fn ($event): string => (string) $event->command, $events);

    expect(collect($commands)->contains(fn (string $cmd): bool => str_contains($cmd, 'taste:ai:prune-prompts')))
        ->toBeTrue();
});

it('caches descriptions and embeddings by capture id and model', function (): void {
    $calls = 0;

    $first = AiCache::rememberDescription('cap-1', 'muse-ember-1.1', function () use (&$calls): array {
        $calls++;

        return ['headline' => 'Editorial'];
    });
    $second = AiCache::rememberDescription('cap-1', 'muse-ember-1.1', function () use (&$calls): array {
        $calls++;

        return ['headline' => 'Should not run'];
    });
    $differentModel = AiCache::rememberDescription('cap-1', 'meta/muse-ember', function () use (&$calls): array {
        $calls++;

        return ['headline' => 'Different model'];
    });

    expect($calls)->toBe(2)
        ->and($first)->toBe(['headline' => 'Editorial'])
        ->and($second)->toBe(['headline' => 'Editorial'])
        ->and($differentModel)->toBe(['headline' => 'Different model'])
        ->and(AiCache::embeddingKey('cap-1', 'image', 'google/gemini-embedding-2'))
        ->not->toBe(AiCache::embeddingKey('cap-1', 'text', 'google/gemini-embedding-2'));
});
