<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use TasteLab\Ai\Decisions\DecisionsRunner;
use TasteLab\Ai\Models\AiCall;
use TasteLab\Decisions\Answers\BoxAnswer;
use TasteLab\Decisions\Answers\ChoiceAnswer;
use TasteLab\Decisions\Answers\NoulAnswer;
use TasteLab\Decisions\Answers\ScoreAnswer;
use TasteLab\Decisions\Exceptions\DecisionHttpException;
use TasteLab\Decisions\Facades\Decisions;

beforeEach(function (): void {
    config([
        'taste.providers.openrouter.key' => 'or-test-key',
        'taste.providers.openrouter.url' => 'https://openrouter.test/api/v1',
        'taste.providers.meta.key' => 'meta-test-key',
        'taste.providers.meta.url' => 'https://api.meta.test/v1',
        'decisions.api_key' => 'or-test-key',
        'decisions.retries' => 0,
    ]);
});

it('configures laravel-decisions from config(taste.decisions)', function (): void {
    expect(config('decisions.model'))->toBe(config('taste.decisions.model'))
        ->and(config('decisions.fallbacks'))->toBe(config('taste.decisions.fallbacks'))
        ->and(config('decisions.timeout'))->toBe(config('taste.decisions.timeout_seconds'))
        ->and(config('decisions.cache.enabled'))->toBeTrue();
});

it('logs every Decisions API attempt via DecisionAttempted including failover attempts', function (): void {
    $attempt = 0;

    Http::fake(function (Request $request) use (&$attempt) {
        $attempt++;

        if ($attempt === 1) {
            return Http::response(['error' => ['message' => 'Jev overloaded']], 503);
        }

        return Http::response([
            'id' => 'dec-123',
            'model' => 'openai/gpt-6-luna-decisions',
            'provider' => 'OpenAI',
            'answers' => [
                'is_finished_site' => [
                    'type' => 'noul',
                    'noul' => 0.92,
                ],
            ],
            'usage' => [
                'prompt_tokens' => 45,
                'completion_tokens' => 0,
                'cost' => 0.000042,
            ],
        ], 200);
    });

    $builder = Decisions::state('Screenshot of a portfolio site')
        ->withoutCache()
        ->noul('is_finished_site', 'Is this a finished site?');

    $result = app(DecisionsRunner::class)->send($builder, task: 'quality_gate');

    expect($result->uncalibrated)->toBeFalse()
        ->and($result->response->noul('is_finished_site')->isYes())->toBeTrue();

    $calls = AiCall::query()->orderBy('attempt')->get();
    expect($calls)->toHaveCount(2)
        ->and($calls[0]->tier)->toBe('decisions')
        ->and($calls[0]->task)->toBe('quality_gate')
        ->and($calls[0]->model)->toBe('typesafe/jev-1.14')
        ->and($calls[0]->success)->toBeFalse()
        ->and($calls[0]->status_code)->toBe(503)
        ->and($calls[1]->model)->toBe('openai/gpt-6-luna-decisions')
        ->and($calls[1]->success)->toBeTrue()
        ->and($calls[1]->cost_usd)->toBe(0.000042);
});

it('does not trigger cheap-tier fallback on 400 or 422 Decisions errors', function (int $status): void {
    Http::fake([
        'https://openrouter.ai/api/alpha/decisions' => Http::response([
            'error' => ['message' => 'Invalid question'],
        ], $status),
    ]);

    $builder = Decisions::state('Some state')
        ->withoutCache()
        ->noul('check', 'Check?');

    expect(fn () => app(DecisionsRunner::class)->send($builder, task: 'tag'))
        ->toThrow(DecisionHttpException::class);

    Http::assertSentCount(1);
    expect(AiCall::query()->count())->toBe(1)
        ->and(AiCall::query()->first()?->success)->toBeFalse();
})->with([400, 422]);

it('falls back to cheap tier JSON and maps Choice, Noul, Score and Box answers flagged as uncalibrated', function (): void {
    Http::fake(function (Request $request) {
        if (str_contains($request->url(), 'decisions')) {
            return Http::response(['error' => ['message' => 'Decisions unavailable']], 503);
        }

        // Cheap tier structured JSON fallback
        return Http::response([
            'model' => 'muse-ember-1.1',
            'choices' => [[
                'message' => [
                    'role' => 'assistant',
                    'content' => json_encode([
                        'visual_style' => ['choice' => 'editorial', 'confidence' => 0.85],
                        'is_finished_site' => ['answer' => true, 'confidence' => 0.9],
                        'density' => ['level' => 2, 'confidence' => 0.7],
                        'hero' => ['top' => 0.05, 'bottom' => 0.55, 'left' => 0.1, 'right' => 0.9, 'confidence' => 0.6],
                    ], JSON_THROW_ON_ERROR),
                ],
                'finish_reason' => 'stop',
            ]],
            'usage' => [
                'prompt_tokens' => 110,
                'completion_tokens' => 45,
                'cost' => 0.00015,
            ],
        ], 200);
    });

    $dataUrl = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';

    $builder = Decisions::state('Evaluate design')
        ->withoutCache()
        ->image($dataUrl)
        ->choice('visual_style', 'Pick style', ['minimal', 'editorial', 'brutalist'])
        ->noul('is_finished_site', 'Finished site?')
        ->score('density', 'Airy to dense', ['1 airy', '2', '3', '4', '5 dense'])
        ->box('hero', 'Hero block');

    $result = app(DecisionsRunner::class)->send($builder, task: 'tag');
    $response = $result->response;

    expect($result->uncalibrated)->toBeTrue()
        ->and($result->fallbackModel)->toBe('muse-ember-1.1')
        ->and(DecisionsRunner::isUncalibrated($response))->toBeTrue();

    expect($response->choice('visual_style'))->toBeInstanceOf(ChoiceAnswer::class)
        ->and($response->choice('visual_style')->choice)->toBe('editorial')
        ->and($response->choice('visual_style')->confidence)->toBeLessThanOrEqual(0.5);

    expect($response->noul('is_finished_site'))->toBeInstanceOf(NoulAnswer::class)
        ->and($response->noul('is_finished_site')->isYes())->toBeTrue();

    expect($response->score('density'))->toBeInstanceOf(ScoreAnswer::class)
        ->and($response->score('density')->position)->toBe(2.0);

    expect($response->box('hero'))->toBeInstanceOf(BoxAnswer::class)
        ->and($response->box('hero')->edges->top)->toBe(0.05)
        ->and($response->box('hero')->edges->bottom)->toBe(0.55);

    // Only typesafe/jev-1.14 is eligible when a Box question is present, so 1 failed decisions attempt + 1 uncalibrated cheap tier attempt
    $calls = AiCall::query()->orderBy('created_at')->get();
    expect($calls->where('tier', 'decisions')->where('success', false)->count())->toBe(1);

    $fallbackCall = $calls->firstWhere('tier', 'cheap');
    expect($fallbackCall)->not->toBeNull()
        ->and($fallbackCall?->success)->toBeTrue()
        ->and($fallbackCall?->uncalibrated)->toBeTrue()
        ->and($fallbackCall?->task)->toBe('tag');
});

it('converts WebP images to PNG before sending to the Decisions API', function (): void {
    $capturedPayload = null;

    Http::fake(function (Request $request) use (&$capturedPayload) {
        $capturedPayload = $request->data();

        return Http::response([
            'id' => 'dec-webp',
            'model' => 'typesafe/jev-1.14',
            'provider' => 'TypeSafe',
            'answers' => [
                'is_finished_site' => ['type' => 'noul', 'noul' => 0.95],
            ],
            'usage' => ['prompt_tokens' => 80, 'completion_tokens' => 0, 'cost' => 0.000042],
        ], 200);
    });

    $im = imagecreatetruecolor(4, 4);
    ob_start();
    imagewebp($im, null, 80);
    $webpBytes = (string) ob_get_clean();
    imagedestroy($im);

    $webpDataUrl = 'data:image/webp;base64,'.base64_encode($webpBytes);

    $builder = Decisions::state('Evaluate fold screenshot')
        ->withoutCache()
        ->image($webpDataUrl)
        ->noul('is_finished_site', 'Is this a finished site?');

    $result = app(DecisionsRunner::class)->send($builder, task: 'quality_gate');

    expect($result->uncalibrated)->toBeFalse()
        ->and($result->response->noul('is_finished_site')->isYes())->toBeTrue();

    $encoded = json_encode($capturedPayload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    expect($encoded)->not->toContain('data:image/webp')
        ->and($encoded)->toContain('data:image/png;base64,');
});
