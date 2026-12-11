<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use TasteLab\Ai\Embeddings\EmbeddingResult;
use TasteLab\Ai\Embeddings\EmbeddingsClient;
use TasteLab\Ai\Exceptions\EmbeddingsException;
use TasteLab\Ai\Models\AiCall;

beforeEach(function (): void {
    config([
        'taste.providers.openrouter.key' => 'or-test-key',
        'taste.providers.openrouter.url' => 'https://openrouter.test/api/v1',
        'taste.embeddings.provider' => 'openrouter',
        'taste.embeddings.model' => 'google/gemini-embedding-2',
    ]);
});

it('embeds text via OpenRouter embeddings endpoint and returns float array, model and dims', function (): void {
    Http::fake([
        'https://openrouter.test/api/v1/embeddings' => Http::response([
            'model' => 'google/gemini-embedding-2',
            'data' => [
                ['embedding' => [0.1, -0.25, 0.75, 0.5]],
            ],
            'usage' => [
                'prompt_tokens' => 14,
                'cost' => 0.000003,
            ],
        ], 200),
    ]);

    $result = app(EmbeddingsClient::class)->embedText('Warm editorial serif layout');

    expect($result->vector)->toBe([0.1, -0.25, 0.75, 0.5])
        ->and($result->model)->toBe('google/gemini-embedding-2')
        ->and($result->dims)->toBe(4)
        ->and($result->costUsd)->toBe(0.000003);

    $packed = $result->packFloat32();
    $unpacked = EmbeddingResult::unpackFloat32($packed);
    expect($unpacked)->toHaveCount(4)
        ->and(round($unpacked[0], 4))->toBe(0.1)
        ->and(round($unpacked[1], 4))->toBe(-0.25);

    $call = AiCall::query()->first();
    expect($call)->not->toBeNull()
        ->and($call?->tier)->toBe('embed')
        ->and($call?->task)->toBe('embed_text')
        ->and($call?->success)->toBeTrue()
        ->and($call?->cost_usd)->toBe(0.000003);
});

it('embeds an image file path using OpenRouter multimodal input payload', function (): void {
    $captured = null;

    Http::fake(function (Request $request) use (&$captured) {
        $captured = $request->data();

        return Http::response([
            'model' => 'google/gemini-embedding-2',
            'data' => [
                ['embedding' => [0.2, 0.4, 0.6]],
            ],
            'usage' => ['prompt_tokens' => 258, 'cost' => 0.00005],
        ], 200);
    });

    $tmpPath = sys_get_temp_dir().'/taste-embed-test-'.uniqid().'.png';
    file_put_contents($tmpPath, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='));

    try {
        $result = app(EmbeddingsClient::class)->embedImage($tmpPath);

        expect($result->dims)->toBe(3)
            ->and($captured['model'])->toBe('google/gemini-embedding-2')
            ->and($captured['input'][0]['content'][0]['type'])->toBe('image_url')
            ->and($captured['input'][0]['content'][0]['image_url']['url'])->toStartWith('data:image/png;base64,');
    } finally {
        @unlink($tmpPath);
    }
});

it('never falls back at request time when embeddings fail', function (): void {
    Http::fake([
        'https://openrouter.test/api/v1/embeddings' => Http::response([
            'error' => ['message' => 'Model overloaded'],
        ], 503),
    ]);

    expect(fn () => app(EmbeddingsClient::class)->embedText('Editorial layout'))
        ->toThrow(EmbeddingsException::class);

    Http::assertSentCount(1);

    $call = AiCall::query()->first();
    expect($call)->not->toBeNull()
        ->and($call?->success)->toBeFalse()
        ->and($call?->status_code)->toBe(503);
});
