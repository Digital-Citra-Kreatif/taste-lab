<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Image as AiImageFacade;
use TasteLab\Ai\Exceptions\SchemaValidationException;
use TasteLab\Ai\Exceptions\TierCallFailedException;
use TasteLab\Ai\Models\AiCall;
use TasteLab\Ai\Support\ImageFormatConverter;
use TasteLab\Ai\Tiers\ModelChain;
use TasteLab\Ai\Tiers\TierClient;

beforeEach(function (): void {
    config([
        'taste.providers.meta.key' => 'meta-test-key',
        'taste.providers.meta.url' => 'https://api.meta.test/v1',
        'taste.providers.openrouter.key' => 'or-test-key',
        'taste.providers.openrouter.url' => 'https://openrouter.test/api/v1',
        'taste.ai.timeout_seconds' => 30,
    ]);
});

it('builds a deduplicated tier chain skipping providers without keys', function (): void {
    config(['taste.providers.meta.key' => null]);

    $chain = app(ModelChain::class)->chain('cheap');

    expect($chain)->toBe([
        ['provider' => 'openrouter', 'model' => 'meta/muse-ember-1.1:free'],
        ['provider' => 'openrouter', 'model' => 'meta/muse-ember'],
    ]);
});

it('fails over across meta and openrouter in configured order and logs every attempt with usage.cost', function (): void {
    $seen = [];

    Http::fake(function (Request $request) use (&$seen) {
        $seen[] = [
            'url' => $request->url(),
            'model' => $request['model'] ?? null,
        ];

        $model = $request['model'] ?? null;

        if ($model === 'muse-ember-1.1') {
            return Http::response(['error' => ['message' => 'Rate limited']], 429);
        }

        if ($model === 'meta/muse-ember-1.1:free') {
            return Http::response(['error' => ['message' => 'Upstream down']], 503);
        }

        return Http::response([
            'id' => 'chatcmpl-123',
            'model' => 'meta/muse-ember',
            'choices' => [[
                'message' => ['role' => 'assistant', 'content' => 'Clean editorial layout.'],
                'finish_reason' => 'stop',
            ]],
            'usage' => [
                'prompt_tokens' => 120,
                'completion_tokens' => 30,
                'cost' => 0.00042,
            ],
        ], 200);
    });

    $related = User::query()->create([
        'name' => 'Related',
        'email' => 'related@example.test',
        'password' => 'StrongPass#2026!',
    ]);

    $response = app(TierClient::class)->run(
        tier: 'cheap',
        task: 'describe',
        prompt: 'Describe this site.',
        instructions: 'Be neutral.',
        related: $related,
    );

    expect($response->text)->toBe('Clean editorial layout.')
        ->and($response->provider)->toBe('openrouter')
        ->and($response->model)->toBe('meta/muse-ember')
        ->and($response->attempt)->toBe(3)
        ->and($response->inputTokens)->toBe(120)
        ->and($response->outputTokens)->toBe(30)
        ->and($response->costUsd)->toBe(0.00042);

    expect($seen)->toBe([
        ['url' => 'https://api.meta.test/v1/chat/completions', 'model' => 'muse-ember-1.1'],
        ['url' => 'https://openrouter.test/api/v1/chat/completions', 'model' => 'meta/muse-ember-1.1:free'],
        ['url' => 'https://openrouter.test/api/v1/chat/completions', 'model' => 'meta/muse-ember'],
    ]);

    $calls = AiCall::query()->orderBy('attempt')->get();
    expect($calls)->toHaveCount(3)
        ->and($calls[0]->success)->toBeFalse()
        ->and($calls[0]->status_code)->toBe(429)
        ->and($calls[0]->provider)->toBe('meta')
        ->and($calls[0]->model)->toBe('muse-ember-1.1')
        ->and($calls[1]->success)->toBeFalse()
        ->and($calls[1]->status_code)->toBe(503)
        ->and($calls[2]->success)->toBeTrue()
        ->and($calls[2]->cost_usd)->toBe(0.00042)
        ->and($calls[2]->related_type)->toBe($related->getMorphClass())
        ->and($calls[2]->related_id)->toBe((string) $related->getKey());
});

it('fails over on 402 insufficient credits and connection timeouts', function (): void {
    $attempt = 0;

    Http::fake(function () use (&$attempt) {
        $attempt++;

        if ($attempt === 1) {
            throw new ConnectionException('Connection timed out');
        }

        if ($attempt === 2) {
            return Http::response(['error' => ['message' => 'Insufficient credits']], 402);
        }

        return Http::response([
            'model' => 'meta/muse-ember',
            'choices' => [[
                'message' => ['role' => 'assistant', 'content' => 'Recovered.'],
                'finish_reason' => 'stop',
            ]],
            'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5, 'cost' => 0.0001],
        ], 200);
    });

    $result = app(TierClient::class)->run('cheap', 'round_summary', 'Summarize.');

    expect($result->text)->toBe('Recovered.')
        ->and($result->attempt)->toBe(3);
    expect(AiCall::query()->count())->toBe(3);
});

it('does not fail over on HTTP 400 or 422 client errors', function (int $status): void {
    Http::fake([
        '*' => Http::response(['error' => ['message' => 'Bad request payload']], $status),
    ]);

    expect(fn () => app(TierClient::class)->run('cheap', 'describe', 'Bad input'))
        ->toThrow(RequestException::class);

    Http::assertSentCount(1);

    $call = AiCall::query()->first();
    expect($call)->not->toBeNull()
        ->and($call?->success)->toBeFalse()
        ->and($call?->status_code)->toBe($status)
        ->and($call?->attempt)->toBe(1);
})->with([400, 422]);

it('performs one repair retry on schema-invalid output before failing over', function (): void {
    $requests = [];

    Http::fake(function (Request $request) use (&$requests) {
        $requests[] = $request->data();
        $callNum = count($requests);

        if ($callNum === 1) {
            // Invalid JSON on primary model (muse-ember-1.1)
            return Http::response([
                'model' => 'muse-ember-1.1',
                'choices' => [[
                    'message' => ['role' => 'assistant', 'content' => '{"headline":"Missing description"}'],
                    'finish_reason' => 'stop',
                ]],
                'usage' => ['prompt_tokens' => 50, 'completion_tokens' => 10],
            ], 200);
        }

        // Repair retry succeeds on the same primary model
        return Http::response([
            'model' => 'muse-ember-1.1',
            'choices' => [[
                'message' => [
                    'role' => 'assistant',
                    'content' => '{"headline":"Minimal grid","description":"Clean editorial homepage."}',
                ],
                'finish_reason' => 'stop',
            ]],
            'usage' => ['prompt_tokens' => 70, 'completion_tokens' => 20],
        ], 200);
    });

    $schema = fn (JsonSchemaTypeFactory $s): array => [
        'headline' => $s->string()->required(),
        'description' => $s->string()->required(),
    ];

    $result = app(TierClient::class)->runStructured(
        tier: 'cheap',
        task: 'describe',
        prompt: 'Describe this design.',
        schema: $schema,
    );

    expect($result->model)->toBe('muse-ember-1.1')
        ->and($result->attempt)->toBe(2)
        ->and($result->structured)->toBe([
            'headline' => 'Minimal grid',
            'description' => 'Clean editorial homepage.',
        ]);

    // Verify repair prompt included the schema validation error
    $repairMessages = $requests[1]['messages'] ?? [];
    $lastMessageContent = $repairMessages[array_key_last($repairMessages)]['content'] ?? '';
    expect($lastMessageContent)->toContain('root.description');

    $calls = AiCall::query()->orderBy('attempt')->get();
    expect($calls)->toHaveCount(2)
        ->and($calls[0]->success)->toBeFalse()
        ->and($calls[0]->error_class)->toBe(SchemaValidationException::class)
        ->and($calls[1]->success)->toBeTrue()
        ->and($calls[1]->model)->toBe('muse-ember-1.1');
});

it('fails over to the next model when the repair retry also fails schema validation', function (): void {
    $modelsCalled = [];

    Http::fake(function (Request $request) use (&$modelsCalled) {
        $model = $request['model'] ?? '';
        $modelsCalled[] = $model;

        if ($model === 'muse-ember-1.1') {
            return Http::response([
                'model' => 'muse-ember-1.1',
                'choices' => [[
                    'message' => ['role' => 'assistant', 'content' => 'not json'],
                    'finish_reason' => 'stop',
                ]],
                'usage' => ['prompt_tokens' => 20, 'completion_tokens' => 5],
            ], 200);
        }

        return Http::response([
            'model' => 'meta/muse-ember-1.1:free',
            'choices' => [[
                'message' => ['role' => 'assistant', 'content' => '{"headline":"OK","description":"Valid"}'],
                'finish_reason' => 'stop',
            ]],
            'usage' => ['prompt_tokens' => 25, 'completion_tokens' => 15, 'cost' => 0.0],
        ], 200);
    });

    $result = app(TierClient::class)->runStructured(
        tier: 'cheap',
        task: 'describe',
        prompt: 'Describe.',
        schema: fn (JsonSchemaTypeFactory $s): array => [
            'headline' => $s->string()->required(),
            'description' => $s->string()->required(),
        ],
    );

    expect($modelsCalled)->toBe([
        'muse-ember-1.1',
        'muse-ember-1.1',
        'meta/muse-ember-1.1:free',
    ])
        ->and($result->model)->toBe('meta/muse-ember-1.1:free')
        ->and($result->attempt)->toBe(3);

    expect(AiCall::query()->count())->toBe(3);
});

it('throws TierCallFailedException when every model in the tier fails', function (): void {
    Http::fake([
        '*' => Http::response(['error' => ['message' => 'Server error']], 500),
    ]);

    expect(fn () => app(TierClient::class)->run('profile', 'profile_write', 'Write profile'))
        ->toThrow(TierCallFailedException::class);

    expect(AiCall::query()->where('success', false)->count())->toBe(3);
});

it('accepts vision images as data URLs and local file paths', function (): void {
    $capturedBodies = [];

    Http::fake(function (Request $request) use (&$capturedBodies) {
        $capturedBodies[] = $request->data();

        return Http::response([
            'model' => 'muse-ember-1.1',
            'choices' => [[
                'message' => ['role' => 'assistant', 'content' => 'Two images seen.'],
                'finish_reason' => 'stop',
            ]],
            'usage' => ['prompt_tokens' => 200, 'completion_tokens' => 10],
        ], 200);
    });

    $tmpPath = sys_get_temp_dir().'/taste-vision-test-'.uniqid().'.png';
    file_put_contents($tmpPath, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='));

    try {
        $dataUrl = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';

        $result = app(TierClient::class)->run(
            tier: 'cheap',
            task: 'describe',
            prompt: 'Inspect screenshots.',
            images: [$dataUrl, $tmpPath],
        );

        expect($result->text)->toBe('Two images seen.');
        $content = $capturedBodies[0]['messages'][0]['content'] ?? [];
        expect($content)->toHaveCount(3)
            ->and($content[1]['type'])->toBe('image_url')
            ->and($content[1]['image_url']['url'])->toStartWith('data:image/png;base64,')
            ->and($content[2]['type'])->toBe('image_url')
            ->and($content[2]['image_url']['url'])->toStartWith('data:image/png;base64,');
    } finally {
        @unlink($tmpPath);
    }
});

it('generates images on the image tier and logs attempts', function (): void {
    AiImageFacade::fake([
        base64_encode('png-bytes-1'),
    ]);

    $result = app(TierClient::class)->generateImage(
        task: 'create_image',
        prompt: 'Minimal architectural hero illustration',
        projectId: 'proj-1',
    );

    expect($result->tier)->toBe('image')
        ->and($result->model)->toBe('google/gemini-nano-banana-3')
        ->and($result->images)->not->toBeNull()
        ->and($result->images?->count())->toBe(1);

    $call = AiCall::query()->first();
    expect($call)->not->toBeNull()
        ->and($call?->tier)->toBe('image')
        ->and($call?->project_id)->toBe('proj-1')
        ->and($call?->success)->toBeTrue();
});

it('converts WebP data URLs and WebP files to PNG before sending to vision models', function (): void {
    $capturedBodies = [];

    Http::fake(function (Request $request) use (&$capturedBodies) {
        $capturedBodies[] = $request->data();

        return Http::response([
            'model' => 'muse-ember-1.1',
            'choices' => [[
                'message' => ['role' => 'assistant', 'content' => 'Converted images seen.'],
                'finish_reason' => 'stop',
            ]],
            'usage' => ['prompt_tokens' => 150, 'completion_tokens' => 10],
        ], 200);
    });

    $im = imagecreatetruecolor(4, 4);
    ob_start();
    imagewebp($im, null, 80);
    $webpBytes = (string) ob_get_clean();
    imagedestroy($im);

    $webpDataUrl = 'data:image/webp;base64,'.base64_encode($webpBytes);
    $tmpWebp = sys_get_temp_dir().'/taste-vision-webp-'.uniqid().'.webp';
    file_put_contents($tmpWebp, $webpBytes);

    try {
        $jpegBytes = ImageFormatConverter::convertWebpBytes($webpBytes, 'jpeg', 85);
        expect(substr($jpegBytes, 0, 2))->toBe("\xFF\xD8");

        $result = app(TierClient::class)->run(
            tier: 'cheap',
            task: 'describe',
            prompt: 'Inspect WebP screenshots.',
            images: [$webpDataUrl, $tmpWebp],
        );

        expect($result->text)->toBe('Converted images seen.');

        $content = $capturedBodies[0]['messages'][0]['content'] ?? [];
        expect($content)->toHaveCount(3)
            ->and($content[1]['image_url']['url'])->toStartWith('data:image/png;base64,')
            ->and($content[2]['image_url']['url'])->toStartWith('data:image/png;base64,');
    } finally {
        @unlink($tmpWebp);
    }
});
