<?php

declare(strict_types=1);

use App\Enums\Taste\DesignStatus;
use App\Models\Taste\Design;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\Request;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Ai\Files\Image as AiImage;
use TasteLab\Ai\Decisions\DecisionsRunner;
use TasteLab\Ai\Tiers\TierClient;
use TasteLab\Ai\Tiers\TierResponse;
use TasteLab\Curation\Exceptions\InsufficientFirecrawlCreditsException;
use TasteLab\Curation\Exceptions\PublishedCapReachedException;
use TasteLab\Curation\Firecrawl\FirecrawlClient;
use TasteLab\Curation\Jobs\CaptureDesignJob;
use TasteLab\Curation\Jobs\MeasureDesignJob;
use TasteLab\Curation\Services\CurationPipeline;
use TasteLab\Decisions\Facades\Decisions;
use TasteLab\Decisions\Requests\DecisionRequest;

beforeEach(function (): void {
    Storage::fake('taste');
    Cache::flush();
    config([
        'taste.firecrawl.key' => 'fc-test-key',
        'taste.firecrawl.url' => 'https://api.firecrawl.test/v2',
        'taste.firecrawl.retries' => 0,
        'taste.firecrawl.credit_floor' => 400,
        'taste.firecrawl.credit_check_ttl_seconds' => 180,
        'taste.curation.capture_queue' => 'captures',
        'taste.curation.capture_rate_per_minute' => 8,
        'taste.curation.published_cap' => 300,
        'taste.ai.ember_tag_timeout_seconds' => 90,
    ]);
});

function captureSafetyPng(int $width, int $height): string
{
    $img = imagecreatetruecolor(max(1, $width), max(1, $height));
    $bg = imagecolorallocate($img, 240, 236, 228);
    $accent = imagecolorallocate($img, 24, 24, 27);
    imagefilledrectangle($img, 0, 0, $width - 1, $height - 1, $bg);
    imagefilledrectangle($img, 20, 20, min($width - 1, 200), min($height - 1, 100), $accent);
    ob_start();
    imagepng($img);
    $bytes = (string) ob_get_clean();
    imagedestroy($img);

    return $bytes;
}

it('puts captures on the dedicated queue with two tries and a rate limit', function (): void {
    $job = new CaptureDesignJob('01testdesignid0000000000');

    $middleware = $job->middleware();

    expect($job->queue)->toBe('captures')
        ->and($job->tries)->toBe(2)
        ->and($job->backoff())->toBe([60])
        ->and(collect($middleware)->contains(fn (object $m): bool => $m instanceof RateLimited))->toBeTrue()
        ->and((int) config('taste.firecrawl.credit_floor'))->toBe(400)
        ->and((int) config('taste.curation.published_cap'))->toBe(300)
        ->and((int) config('taste.curation.capture_rate_per_minute'))->toBe(8)
        ->and((int) config('taste.ai.ember_tag_timeout_seconds'))->toBe(90);
});

it('stops before scraping when Firecrawl credits are below the floor', function (): void {
    $scrapeCalls = 0;

    Http::fake(function (Request $request) use (&$scrapeCalls) {
        if (str_ends_with($request->url(), '/team/credit-usage')) {
            return Http::response(['success' => true, 'data' => ['remainingCredits' => 399]], 200);
        }

        $scrapeCalls++;

        return Http::response(['success' => true, 'data' => []], 200);
    });

    $design = Design::factory()->pending()->create(['url' => 'https://below-floor.example.test']);

    expect(fn (): mixed => dispatch_sync(new CaptureDesignJob($design->id)))
        ->toThrow(InsufficientFirecrawlCreditsException::class)
        ->and($scrapeCalls)->toBe(0)
        ->and($design->fresh()->capture_failed_at)->toBeNull();
});

it('captures when credits are above the floor and caches the credit check', function (): void {
    $creditCalls = 0;
    $scrapeCalls = 0;
    $foldBytes = captureSafetyPng(1440, 900);
    $fullBytes = captureSafetyPng(360, 1200);
    $mobileBytes = captureSafetyPng(390, 900);

    Http::fake(function (Request $request) use (&$creditCalls, &$scrapeCalls, $foldBytes, $fullBytes, $mobileBytes) {
        $url = $request->url();

        if (str_ends_with($url, '/team/credit-usage')) {
            $creditCalls++;

            return Http::response(['success' => true, 'data' => ['remainingCredits' => 976]], 200);
        }

        if (str_ends_with($url, '/scrape')) {
            $scrapeCalls++;

            return Http::response([
                'success' => true,
                'data' => [
                    'rawHtml' => '<!doctype html><html><body><section>Hero</section></body></html>',
                    'screenshot' => 'https://cdn.firecrawl.test/full.png',
                    'actions' => ['screenshots' => ['https://cdn.firecrawl.test/fold.png', 'https://cdn.firecrawl.test/mobile.png']],
                    'branding' => ['brandName' => 'Floor Studio'],
                    'links' => [],
                    'metadata' => ['statusCode' => 200, 'title' => 'Floor Studio', 'creditsUsed' => 1],
                ],
            ], 200);
        }

        return match ($url) {
            'https://cdn.firecrawl.test/fold.png' => Http::response($foldBytes, 200, ['Content-Type' => 'image/png']),
            'https://cdn.firecrawl.test/full.png' => Http::response($fullBytes, 200, ['Content-Type' => 'image/png']),
            'https://cdn.firecrawl.test/mobile.png' => Http::response($mobileBytes, 200, ['Content-Type' => 'image/png']),
            default => Http::response('', 404),
        };
    });

    $design = Design::factory()->pending()->create([
        'url' => 'https://above-floor.example.test',
        'site_name' => null,
    ]);

    dispatch_sync(new CaptureDesignJob($design->id));

    expect($scrapeCalls)->toBe(1)
        ->and($creditCalls)->toBe(1)
        ->and($design->fresh()->current_capture_id)->not->toBeNull();

    // Within the TTL the cached credit reading is reused (no second API call).
    $client = app(FirecrawlClient::class);
    expect($client->remainingCredits())->toBe(976)
        ->and($creditCalls)->toBe(1);
});

it('stops starting new captures when the published cap is reached', function (): void {
    config(['taste.curation.published_cap' => 1]);

    Design::factory()->create(['status' => DesignStatus::Published]);

    $scrapeCalls = 0;
    Http::fake(function (Request $request) use (&$scrapeCalls) {
        $scrapeCalls++;

        return Http::response('', 404);
    });

    $design = Design::factory()->pending()->create(['url' => 'https://capped.example.test']);

    expect(fn (): mixed => dispatch_sync(new CaptureDesignJob($design->id)))
        ->toThrow(PublishedCapReachedException::class)
        ->and($scrapeCalls)->toBe(0)
        ->and($design->fresh()->capture_failed_at)->toBeNull();
});

it('marks a design capture-failed after final failure and never auto-retries it', function (): void {
    $design = Design::factory()->pending()->create(['url' => 'https://always-fails.example.test']);
    $job = new CaptureDesignJob($design->id);

    // Run-level stop conditions are not per-design failures.
    $job->failed(new InsufficientFirecrawlCreditsException('floor'));
    expect($design->fresh()->capture_failed_at)->toBeNull();

    $job->failed(new PublishedCapReachedException('cap'));
    expect($design->fresh()->capture_failed_at)->toBeNull();

    $job->failed(new RuntimeException('Firecrawl timed out'));
    expect($design->fresh()->capture_failed_at)->not->toBeNull();

    // A later (non-forced) dispatch is a no-op: no Firecrawl call is made.
    $scrapeCalls = 0;
    Http::fake(function (Request $request) use (&$scrapeCalls) {
        $scrapeCalls++;

        return Http::response('', 404);
    });

    dispatch_sync(new CaptureDesignJob($design->id));

    expect($scrapeCalls)->toBe(0);
});

it('does not dispatch pipelines for capture-failed designs or beyond the published cap', function (): void {
    Queue::fake();

    $failed = Design::factory()->pending()->create([
        'url' => 'https://marked-failed.example.test',
        'capture_failed_at' => now(),
    ]);

    app(CurationPipeline::class)->dispatchPipeline($failed);
    Queue::assertNothingPushed();

    config(['taste.curation.published_cap' => 1]);
    Design::factory()->create(['status' => DesignStatus::Published]);
    $fresh = Design::factory()->pending()->create(['url' => 'https://over-cap.example.test']);

    app(CurationPipeline::class)->dispatchPipeline($fresh);
    Queue::assertNothingPushed();
});

it('caps per-design AI font classifications during measurement', function (): void {
    config(['taste.curation.max_unknown_font_classifications' => 3]);

    $families = [];
    for ($i = 1; $i <= 12; $i++) {
        $families["primary{$i}"] = "ZqxwUnknownFoundry{$i}";
    }

    $design = createCapturedDesign(
        '<html><body><header>H</header><section>S</section></body></html>',
        ['typography' => ['fontFamilies' => $families, 'fontSizes' => ['h1' => '64px', 'body' => '16px']]],
    );

    Decisions::fake(fn (DecisionRequest $request): array => [
        'answers' => [
            'font_category' => [
                'type' => 'choice',
                'choice' => 'sans',
                'probabilities' => ['serif' => 0.05, 'sans' => 0.9, 'mono' => 0.02, 'display' => 0.03],
                'confidence' => 0.9,
            ],
        ],
        'usage' => ['input_tokens' => 50, 'output_tokens' => 0, 'cost' => 0.00002],
    ]);

    dispatch_sync(new MeasureDesignJob($design->id));

    Decisions::assertSentCount(3);

    $measured = $design->fresh()->currentCapture->measured;
    expect($measured['unknown_fonts_unresolved'])->toHaveCount(9)
        ->and($measured['m_font_count'])->toBe(12);
});

it('uses the 90s Ember tag timeout for tag tasks in ember-only mode', function (): void {
    config([
        'taste.ai_profile' => 'ember',
        'taste.ai.timeout_seconds' => 240,
        'taste.ai.ember_tag_timeout_seconds' => 90,
    ]);

    $fake = new class extends TierClient
    {
        public ?int $seenTimeout = null;

        public bool $timeoutWasSet = false;

        public function __construct() {}

        /**
         * @param  array<string, Type>|(Closure(JsonSchema): array<string, Type>)  $schema
         * @param  list<string|AiImage>  $images
         * @param  (Closure(array<string, mixed>): list<string>)|null  $validator
         */
        public function runStructured(
            string $tier,
            string $task,
            string $prompt,
            array|Closure $schema,
            ?string $instructions = null,
            array $images = [],
            ?Closure $validator = null,
            ?int $timeout = null,
            ?Model $related = null,
            ?string $projectId = null,
            ?string $scope = null,
            bool $uncalibrated = false,
        ): TierResponse {
            $this->seenTimeout = $timeout;
            $this->timeoutWasSet = $timeout !== null;

            return new TierResponse(
                tier: $tier,
                provider: 'meta',
                model: 'muse-ember-1.1',
                attempt: 1,
                text: '{}',
                structured: ['is_finished_site' => ['answer' => true, 'confidence' => 0.9]],
            );
        }
    };

    app()->instance(TierClient::class, $fake);

    $tagBuilder = Decisions::state('Screenshot of a finished site')
        ->withoutCache()
        ->noul('is_finished_site', 'Is this a finished site?');

    app(DecisionsRunner::class)->send($tagBuilder, task: 'tag');

    expect($fake->seenTimeout)->toBe(90);

    $qualityBuilder = Decisions::state('Screenshot of a finished site')
        ->withoutCache()
        ->noul('is_finished_site', 'Is this a finished site?');

    app(DecisionsRunner::class)->send($qualityBuilder, task: 'quality_gate');

    // Non-tag tasks keep the default (null => global timeout applies).
    expect($fake->timeoutWasSet)->toBeFalse()
        ->and($fake->seenTimeout)->toBeNull();
});
