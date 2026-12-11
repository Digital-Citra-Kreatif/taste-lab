<?php

declare(strict_types=1);

use App\Enums\Taste\CrawlRunStatus;
use App\Enums\Taste\DesignStatus;
use App\Enums\Taste\SourceKind;
use App\Models\Taste\CrawlRun;
use App\Models\Taste\Design;
use App\Models\Taste\DesignCapture;
use App\Models\Taste\Source;
use Database\Seeders\SourcesSeeder;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use TasteLab\Curation\Jobs\CaptureDesignJob;
use TasteLab\Curation\Jobs\DiscoverSourceJob;
use TasteLab\Curation\Services\CurationPipeline;

function pngBytes(int $width, int $height, int $r = 240, int $g = 236, int $b = 228): string
{
    $img = imagecreatetruecolor(max(1, $width), max(1, $height));
    $bg = imagecolorallocate($img, $r, $g, $b);
    $accent = imagecolorallocate($img, 24, 24, 27);
    imagefilledrectangle($img, 0, 0, $width - 1, $height - 1, $bg);
    imagefilledrectangle($img, 20, 20, min($width - 1, 200), min($height - 1, 100), $accent);
    ob_start();
    imagepng($img);
    $bytes = (string) ob_get_clean();
    imagedestroy($img);

    return $bytes;
}

beforeEach(function (): void {
    Storage::fake('taste');
    config([
        'taste.firecrawl.key' => 'fc-test-key',
        'taste.firecrawl.url' => 'https://api.firecrawl.test/v2',
        'taste.firecrawl.retries' => 0,
    ]);
});

it('seeds all SPEC 6.2 galleries and imajiner.id/portfolio as an own source idempotently', function (): void {
    $this->seed(SourcesSeeder::class);
    $this->seed(SourcesSeeder::class);

    $sources = Source::query()->get();
    expect($sources)->toHaveCount(10);

    $galleries = $sources->where('kind', SourceKind::Gallery)->pluck('name')->all();
    expect($galleries)->toEqualCanonicalizing([
        'Awwwards',
        'Godly',
        'Land-book',
        'Siteinspire',
        'Lapa Ninja',
        'One Page Love',
        'Minimal Gallery',
        'Httpster',
        'Hoverstat.es',
    ]);

    /** @var Source $own */
    $own = $sources->firstWhere('kind', SourceKind::Own);
    expect($own->name)->toBe('imajiner.id/portfolio')
        ->and($own->config['url'] ?? null)->toBe('https://imajiner.id/portfolio');
});

it('discovers outbound site links from gallery index and detail pages without capturing gallery URLs', function (): void {
    $source = Source::factory()->create([
        'name' => 'Godly',
        'kind' => SourceKind::Gallery,
        'config' => [
            'url' => 'https://godly.website/',
            'discovery_mode' => 'scrape_then_details',
            'detail_url_pattern' => '#^https?://(www\.)?godly\.website/website/[^/]+/?$#i',
            'max_detail_pages' => 5,
            'outbound_exclude_hosts' => ['godly.website'],
        ],
    ]);

    Http::fake(function (Request $request) {
        $url = $request['url'] ?? '';

        if ($url === 'https://godly.website/') {
            return Http::response([
                'success' => true,
                'data' => [
                    'links' => [
                        'https://godly.website/website/alpha-studio',
                        'https://twitter.com/godlywebsite',
                    ],
                    'rawHtml' => '<a href="https://godly.website/website/beta-works">Beta</a>',
                    'metadata' => ['creditsUsed' => 1],
                ],
            ], 200);
        }

        if ($url === 'https://godly.website/website/alpha-studio') {
            return Http::response([
                'success' => true,
                'data' => [
                    'links' => [
                        'https://alphastudio.example.test/?utm_source=godly&ref=123',
                        'https://instagram.com/alphastudio',
                    ],
                    'rawHtml' => '',
                    'metadata' => ['creditsUsed' => 1],
                ],
            ], 200);
        }

        return Http::response([
            'success' => true,
            'data' => [
                'links' => ['https://betaworks.example.test/'],
                'rawHtml' => '',
                'metadata' => ['creditsUsed' => 1],
            ],
        ], 200);
    });

    dispatch_sync(new DiscoverSourceJob($source->id, dispatchPipeline: false));
    // Second run should skip existing normalized URLs
    dispatch_sync(new DiscoverSourceJob($source->id, dispatchPipeline: false));

    $designs = Design::query()->orderBy('url')->get();
    expect($designs)->toHaveCount(2)
        ->and($designs->pluck('url')->all())->toBe([
            'https://alphastudio.example.test',
            'https://betaworks.example.test',
        ])
        ->and($designs->every(fn (Design $d): bool => $d->status === DesignStatus::Pending))->toBeTrue();

    $runs = CrawlRun::query()->where('source_id', $source->id)->orderBy('created_at')->get();
    expect($runs)->toHaveCount(2)
        ->and($runs[0]->status)->toBe(CrawlRunStatus::Completed)
        ->and($runs[0]->stats['discovered'])->toBe(2)
        ->and($runs[1]->stats['discovered'])->toBe(0)
        ->and($runs[1]->stats['skipped_existing'])->toBe(2);
});

it('discovers own, manual, and gap-fill search sources', function (): void {
    $own = Source::factory()->own()->create([
        'config' => [
            'urls' => [
                ['url' => 'https://client-a.example.test/', 'name' => 'Client A'],
                ['url' => 'https://client-b.example.test/', 'name' => 'Client B'],
            ],
        ],
    ]);

    $manual = Source::factory()->manual()->create([
        'config' => ['urls' => ['https://manual-pick.example.test']],
    ]);

    Http::fake([
        'https://api.firecrawl.test/v2/search' => Http::response([
            'success' => true,
            'data' => [
                ['url' => 'https://brutalist-agency.example.test', 'title' => 'Brutalist Agency'],
                ['url' => 'https://dribbble.com/shots/123', 'title' => 'Excluded Aggregator'],
            ],
        ], 200),
    ]);

    $pipeline = app(CurationPipeline::class);
    $ownRun = $pipeline->discoverSource($own, dispatchPipeline: false);
    $manualRun = $pipeline->discoverSource($manual, dispatchPipeline: false);
    $gapRun = $pipeline->fillGap('visual_style', 'brutalist', limit: 5, dispatchPipeline: false);

    expect($ownRun->stats['discovered'])->toBe(2)
        ->and($manualRun->stats['discovered'])->toBe(1)
        ->and($gapRun->stats['discovered'])->toBe(1)
        ->and(Design::query()->where('url', 'https://brutalist-agency.example.test')->exists())->toBeTrue()
        ->and(Design::query()->where('url', 'https://dribbble.com/shots/123')->exists())->toBeFalse();
});

it('captures WebP, fold PNG, thumb, blurhash, gzipped HTML, branding JSON, truncates >12000px, and honours recapture policy', function (): void {
    $foldBytes = pngBytes(1440, 900);
    // Simulate a very tall page (144x1300 scaled or 1440x13000? Use 1440x12500? Fast with 360x3200 -> scales to 1440x12800!)
    $fullBytes = pngBytes(360, 3200);
    $mobileBytes = pngBytes(390, 9000);

    $scrapeCalls = 0;

    Http::fake(function (Request $request) use (&$scrapeCalls, $foldBytes, $fullBytes, $mobileBytes) {
        $url = $request->url();

        if (str_ends_with($url, '/scrape')) {
            $scrapeCalls++;

            return Http::response([
                'success' => true,
                'data' => [
                    'rawHtml' => '<!doctype html><html><head><title>Studio</title></head><body><section>Hero</section></body></html>',
                    'screenshot' => 'https://cdn.firecrawl.test/full.png',
                    'actions' => [
                        'screenshots' => [
                            'https://cdn.firecrawl.test/fold.png',
                            'https://cdn.firecrawl.test/mobile.png',
                        ],
                    ],
                    'branding' => [
                        'brandName' => 'Minimal Studio',
                        'colors' => ['background' => '#F0ECE4', 'primary' => '#18181B'],
                    ],
                    'links' => ['https://studio.example.test/work'],
                    'metadata' => ['statusCode' => 200, 'title' => 'Minimal Studio', 'creditsUsed' => 1],
                ],
            ], 200);
        }

        if ($url === 'https://cdn.firecrawl.test/fold.png') {
            return Http::response($foldBytes, 200, ['Content-Type' => 'image/png']);
        }
        if ($url === 'https://cdn.firecrawl.test/full.png') {
            return Http::response($fullBytes, 200, ['Content-Type' => 'image/png']);
        }
        if ($url === 'https://cdn.firecrawl.test/mobile.png') {
            return Http::response($mobileBytes, 200, ['Content-Type' => 'image/png']);
        }

        return Http::response('', 404);
    });

    $design = Design::factory()->pending()->create([
        'url' => 'https://studio.example.test',
        'site_name' => null,
    ]);

    dispatch_sync(new CaptureDesignJob($design->id));

    $design->refresh();
    /** @var DesignCapture $capture1 */
    $capture1 = $design->currentCapture;
    $disk = Storage::disk('taste');

    expect($scrapeCalls)->toBe(1)
        ->and($design->site_name)->toBe('Minimal Studio')
        ->and($design->status)->toBe(DesignStatus::Processing)
        ->and($capture1)->not->toBeNull()
        ->and($capture1->full_truncated)->toBeTrue()
        ->and($capture1->blurhash)->toBeString()->not->toBeEmpty()
        ->and($disk->exists($capture1->fold_path))->toBeTrue()
        ->and($disk->exists($capture1->firecrawl_meta['fold_png_path']))->toBeTrue()
        ->and($disk->exists($capture1->full_path))->toBeTrue()
        ->and($disk->exists($capture1->mobile_path))->toBeTrue()
        ->and($disk->exists($capture1->thumb_path))->toBeTrue()
        ->and($disk->exists($capture1->html_path))->toBeTrue()
        ->and(gzdecode((string) $disk->get($capture1->html_path)))->toContain('<section>Hero</section>');

    // Re-running within 12 months is idempotent (no new Firecrawl call or capture row)
    dispatch_sync(new CaptureDesignJob($design->id));
    expect($scrapeCalls)->toBe(1)
        ->and(DesignCapture::query()->where('design_id', $design->id)->count())->toBe(1);

    // Aging capture past 12 months triggers a new capture row while keeping the old one
    $capture1->forceFill(['captured_at' => now()->subMonths(13)])->save();
    dispatch_sync(new CaptureDesignJob($design->id));

    $design->refresh();
    expect($scrapeCalls)->toBe(2)
        ->and(DesignCapture::query()->where('design_id', $design->id)->count())->toBe(2)
        ->and($design->current_capture_id)->not->toBe($capture1->id);
});
