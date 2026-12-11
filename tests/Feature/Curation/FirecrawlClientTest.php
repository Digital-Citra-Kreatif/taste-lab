<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use TasteLab\Ai\Exceptions\BudgetExceededException;
use TasteLab\Ai\Models\AiCall;
use TasteLab\Curation\Exceptions\FirecrawlException;
use TasteLab\Curation\Firecrawl\FirecrawlClient;

beforeEach(function (): void {
    Sleep::fake();
    config([
        'taste.firecrawl.key' => 'fc-test-key',
        'taste.firecrawl.url' => 'https://api.firecrawl.test/v2',
        'taste.firecrawl.retries' => 2,
        'taste.firecrawl.retry_delay_ms' => 10,
        'taste.firecrawl.credit_usd_estimate' => 0.005,
    ]);
});

it('scrapes a URL with retries on 429/503 and logs attempts into taste_ai_calls', function (): void {
    $calls = 0;

    Http::fake(function (Request $request) use (&$calls) {
        $calls++;
        if ($calls === 1) {
            return Http::response(['error' => 'Rate limit'], 429, ['Retry-After' => '1']);
        }

        return Http::response([
            'success' => true,
            'data' => [
                'rawHtml' => '<html><body><h1>Hello</h1></body></html>',
                'screenshot' => 'https://cdn.firecrawl.test/full.png',
                'actions' => [
                    'screenshots' => [
                        'https://cdn.firecrawl.test/fold.png',
                        'https://cdn.firecrawl.test/mobile.png',
                    ],
                ],
                'branding' => ['brandName' => 'Test Studio'],
                'links' => ['https://example.test/about'],
                'metadata' => ['statusCode' => 200, 'title' => 'Test Studio', 'creditsUsed' => 1],
            ],
        ], 200);
    });

    $result = app(FirecrawlClient::class)->scrapeForCapture('https://example.test');

    expect($result->rawHtml)->toContain('<h1>Hello</h1>')
        ->and($result->foldScreenshotSource)->toBe('https://cdn.firecrawl.test/fold.png')
        ->and($result->fullScreenshotSource)->toBe('https://cdn.firecrawl.test/full.png')
        ->and($result->mobileScreenshotSource)->toBe('https://cdn.firecrawl.test/mobile.png')
        ->and($result->branding)->toBe(['brandName' => 'Test Studio'])
        ->and($result->links)->toBe(['https://example.test/about']);

    $logs = AiCall::query()->orderBy('attempt')->get();
    expect($logs)->toHaveCount(2)
        ->and($logs[0]->task)->toBe('firecrawl')
        ->and($logs[0]->scope)->toBe('curation')
        ->and($logs[0]->success)->toBeFalse()
        ->and($logs[0]->status_code)->toBe(429)
        ->and($logs[1]->success)->toBeTrue()
        ->and($logs[1]->cost_usd)->toBe(0.005)
        ->and($logs[1]->meta['credits_used'])->toBe(1);
});

it('falls back to action-free mobile scrape when actions trigger 500 SCRAPE_ACTION_ERROR', function (): void {
    $attempt = 0;

    Http::fake(function (Request $request) use (&$attempt) {
        $attempt++;
        $body = $request->data();

        if ($attempt === 1) {
            expect(count($body['actions'] ?? []))->toBe(3);

            return Http::response(['success' => false, 'error' => 'SCRAPE_ACTION_ERROR'], 500);
        }

        // Retries exhausted on first post (retries=2 -> 3 attempts), then fallback payload has 1 fold action
        if (count($body['actions'] ?? []) === 3) {
            return Http::response(['success' => false, 'error' => 'SCRAPE_ACTION_ERROR'], 500);
        }

        return Http::response([
            'success' => true,
            'data' => [
                'rawHtml' => '<html></html>',
                'screenshot' => 'https://cdn.firecrawl.test/full.png',
                'actions' => ['screenshots' => ['https://cdn.firecrawl.test/fold.png']],
                'metadata' => ['statusCode' => 200, 'creditsUsed' => 1],
            ],
        ], 200);
    });

    $result = app(FirecrawlClient::class)->scrapeForCapture('https://picky.example.test');

    expect($result->foldScreenshotSource)->toBe('https://cdn.firecrawl.test/fold.png')
        ->and($result->mobileScreenshotSource)->toBeNull();
});

it('supports map and search endpoints and enforces curation budget guard', function (): void {
    Http::fake([
        'https://api.firecrawl.test/v2/map' => Http::response([
            'success' => true,
            'links' => ['https://gallery.test/sites/one', 'https://gallery.test/sites/two'],
        ], 200),
        'https://api.firecrawl.test/v2/search' => Http::response([
            'success' => true,
            'data' => [
                ['url' => 'https://brutalist.example.test', 'title' => 'Brutalist Studio', 'description' => 'Raw site'],
            ],
        ], 200),
    ]);

    $client = app(FirecrawlClient::class);
    expect($client->map('https://gallery.test'))->toHaveCount(2)
        ->and($client->search('brutalist website')[0]['url'])->toBe('https://brutalist.example.test');

    // Trip curation monthly budget
    config(['taste.budgets.curation_monthly_usd' => 0.01]);
    AiCall::query()->create([
        'task' => 'describe',
        'scope' => 'curation',
        'tier' => 'cheap',
        'provider' => 'meta',
        'model' => 'muse-ember-1.1',
        'attempt' => 1,
        'success' => true,
        'cost_usd' => 0.02,
        'latency_ms' => 50,
    ]);

    expect(fn () => $client->map('https://gallery.test'))->toThrow(BudgetExceededException::class);
});

it('does not retry on 401 unauthorized errors', function (): void {
    Http::fake([
        '*' => Http::response(['success' => false, 'error' => 'Invalid API key'], 401),
    ]);

    expect(fn () => app(FirecrawlClient::class)->map('https://gallery.test'))
        ->toThrow(FirecrawlException::class);

    Http::assertSentCount(1);
});
