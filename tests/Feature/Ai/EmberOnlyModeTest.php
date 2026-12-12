<?php

declare(strict_types=1);

use App\Enums\Taste\AttributeSource;
use App\Enums\Taste\DesignStatus;
use App\Models\Taste\Design;
use App\Models\Taste\DesignAttribute;
use App\Models\Taste\DesignCapture;
use App\Models\Taste\Generation;
use App\Models\Taste\TaxonomyAttribute;
use App\Models\User;
use App\Services\Taste\Create\CloneCheckService;
use Database\Seeders\TaxonomyV1Seeder;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use TasteLab\Ai\Config\AiProfile;
use TasteLab\Ai\Decisions\DecisionsRunner;
use TasteLab\Ai\Embeddings\EmbeddingsClient;
use TasteLab\Ai\Exceptions\EmbeddingsException;
use TasteLab\Ai\Models\AiCall;
use TasteLab\Ai\Tiers\ModelChain;
use TasteLab\Ai\Tiers\TierClient;
use TasteLab\Curation\Jobs\EmbedDesignJob;
use TasteLab\Curation\Services\CurationPipeline;
use TasteLab\Curation\Services\DescriptionService;
use TasteLab\Curation\Services\EmbeddingService;
use TasteLab\Curation\Services\MeasurementService;
use TasteLab\Curation\Services\QualityGateService;
use TasteLab\Decisions\Facades\Decisions;
use TasteLab\Library\Services\EmbeddingMatrixService;
use TasteLab\Settings\TasteSettings;

beforeEach(function (): void {
    config([
        'taste.providers.meta.key' => 'meta-test-key',
        'taste.providers.meta.url' => 'https://api.meta.test/v1',
        'taste.providers.openrouter.key' => 'or-test-key',
        'taste.providers.openrouter.url' => 'https://openrouter.test/api/v1',
        'decisions.api_key' => 'or-test-key',
        'decisions.retries' => 0,
    ]);
});

function emberModeDesignWithFold(array $attrs = [], ?string $perceptualHash = null): Design
{
    $design = Design::factory()->processing()->create($attrs);
    $captureId = 'cap-ember-'.strtolower($design->id);
    $dir = "captures/{$design->id}/{$captureId}";

    $img = imagecreatetruecolor(1440, 900);
    $bg = imagecolorallocate($img, 240, 240, 240);
    imagefilledrectangle($img, 0, 0, 1439, 899, $bg);
    ob_start();
    imagepng($img);
    $png = (string) ob_get_clean();
    imagedestroy($img);

    $disk = Storage::disk('taste');
    $disk->put("{$dir}/fold.png", $png);
    $disk->put("{$dir}/fold.webp", $png);

    $capture = DesignCapture::query()->create([
        'id' => $captureId,
        'design_id' => $design->id,
        'captured_at' => now(),
        'fold_path' => "{$dir}/fold.webp",
        'firecrawl_meta' => ['fold_png_path' => "{$dir}/fold.png"],
        'measured' => $perceptualHash !== null ? ['perceptual_hash' => $perceptualHash] : null,
    ]);

    $design->forceFill(['current_capture_id' => $capture->id])->save();

    return $design->fresh();
}

it('pins cheap, profile and create tiers to a single Meta Ember step with no OpenRouter fallbacks', function (): void {
    config(['taste.ai_profile' => 'ember']);

    $chain = app(ModelChain::class);

    expect(AiProfile::isEmberOnly())->toBeTrue()
        ->and($chain->chain('cheap'))->toBe([['provider' => 'meta', 'model' => 'muse-ember-1.1']])
        ->and($chain->chain('profile'))->toBe([['provider' => 'meta', 'model' => 'muse-ember-1.1']])
        ->and($chain->chain('create'))->toBe([['provider' => 'meta', 'model' => 'muse-ember-1.1']])
        ->and($chain->chain('image'))->toBe([]);
});

it('runs the profile tier on Meta only in ember mode', function (): void {
    config(['taste.ai_profile' => 'ember']);

    $urls = [];
    Http::fake(function (Request $request) use (&$urls) {
        $urls[] = $request->url();

        return Http::response([
            'model' => 'muse-ember-1.1',
            'choices' => [[
                'message' => ['role' => 'assistant', 'content' => 'Profile narrative.'],
                'finish_reason' => 'stop',
            ]],
            'usage' => ['prompt_tokens' => 90, 'completion_tokens' => 20, 'cost' => 0.0002],
        ], 200);
    });

    $result = app(TierClient::class)->run('profile', 'profile_write', 'Write profile');

    expect($result->provider)->toBe('meta')
        ->and($result->model)->toBe('muse-ember-1.1')
        ->and($urls)->toBe(['https://api.meta.test/v1/chat/completions']);
});

it('routes Decisions straight to the Ember fallback without calling the Decisions API', function (): void {
    config(['taste.ai_profile' => 'ember']);

    $decisionsHits = 0;
    Http::fake(function (Request $request) use (&$decisionsHits) {
        if (str_contains($request->url(), 'decisions')) {
            $decisionsHits++;

            return Http::response(['error' => ['message' => 'should not be called']], 503);
        }

        return Http::response([
            'model' => 'muse-ember-1.1',
            'choices' => [[
                'message' => [
                    'role' => 'assistant',
                    'content' => json_encode([
                        'is_finished_site' => ['answer' => true, 'confidence' => 0.9],
                    ], JSON_THROW_ON_ERROR),
                ],
                'finish_reason' => 'stop',
            ]],
            'usage' => ['prompt_tokens' => 60, 'completion_tokens' => 15, 'cost' => 0.0001],
        ], 200);
    });

    $builder = Decisions::state('Screenshot of a finished site')
        ->withoutCache()
        ->noul('is_finished_site', 'Is this a finished site?');

    $result = app(DecisionsRunner::class)->send($builder, task: 'quality_gate');

    expect($decisionsHits)->toBe(0)
        ->and($result->uncalibrated)->toBeTrue()
        ->and($result->fallbackModel)->toBe('muse-ember-1.1')
        ->and($result->response->noul('is_finished_site')->isYes())->toBeTrue();

    $fallbackCall = AiCall::query()->where('tier', 'cheap')->first();
    expect($fallbackCall)->not->toBeNull()
        ->and($fallbackCall?->provider)->toBe('meta')
        ->and($fallbackCall?->uncalibrated)->toBeTrue();
});

it('sends text-only Decisions fallbacks (no image attachments) in ember mode', function (): void {
    config(['taste.ai_profile' => 'ember']);

    $payloads = [];
    Http::fake(function (Request $request) use (&$payloads) {
        $payloads[] = $request->data();

        return Http::response([
            'model' => 'muse-ember-1.1',
            'choices' => [[
                'message' => [
                    'role' => 'assistant',
                    'content' => json_encode([
                        'is_finished_site' => ['answer' => true, 'confidence' => 0.8],
                    ], JSON_THROW_ON_ERROR),
                ],
                'finish_reason' => 'stop',
            ]],
            'usage' => ['prompt_tokens' => 50, 'completion_tokens' => 10, 'cost' => 0.0],
        ], 200);
    });

    $dataUrl = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';

    $builder = Decisions::state('Screenshot attached')
        ->withoutCache()
        ->image($dataUrl)
        ->noul('is_finished_site', 'Finished?');

    $result = app(DecisionsRunner::class)->send($builder, task: 'quality_gate');

    expect($result->uncalibrated)->toBeTrue()
        ->and($payloads)->not->toBeEmpty();

    $encoded = json_encode($payloads, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    expect($encoded)->not->toContain('image_url')
        ->and($encoded)->not->toContain('data:image/png');
});

it('describes from measured facts without images in ember mode', function (): void {
    config(['taste.ai_profile' => 'ember']);
    Storage::fake('taste');

    $design = emberModeDesignWithFold();
    $design->currentCapture->forceFill([
        'measured' => [
            'perceptual_hash' => 'ffffffffffffffff',
            'palette' => [['hex' => '#111111', 'share' => 0.6], ['hex' => '#EEEEEE', 'share' => 0.4]],
            'm_lightness' => 0.4,
            'm_saturation' => 0.1,
            'm_contrast_ratio' => 12.0,
            'm_palette_size' => 2,
            'fonts' => [['name' => 'Inter', 'category' => 'sans']],
            'm_serif_share' => 0.0,
            'm_type_ratio' => 2.5,
            'm_page_length' => 4000,
            'm_section_count' => 5,
            'm_image_share' => 0.2,
            'motion_libs' => ['bitmask' => 0, 'libs' => []],
        ],
    ])->save();

    $payloads = [];
    Http::fake(function (Request $request) use (&$payloads) {
        $payloads[] = $request->data();

        return Http::response([
            'model' => 'muse-ember-1.1',
            'choices' => [[
                'message' => [
                    'role' => 'assistant',
                    'content' => json_encode([
                        'headline_summary' => 'Dark minimal layout with light text on deep backgrounds.',
                        'description' => 'The page uses a dark background with light text, a restrained two-colour palette, sans-serif typography with a moderate heading scale, five sections over a long single column, and limited imagery share across the fold.',
                    ], JSON_THROW_ON_ERROR),
                ],
                'finish_reason' => 'stop',
            ]],
            'usage' => ['prompt_tokens' => 120, 'completion_tokens' => 60, 'cost' => 0.0],
        ], 200);
    });

    $described = app(DescriptionService::class)->describe($design, force: true);

    expect($described->headline_summary)->toContain('Dark minimal')
        ->and($described->description)->toContain('dark background');

    $encoded = json_encode($payloads, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    expect($encoded)->not->toContain('image_url')
        ->and($encoded)->toContain('Measured facts');
});

it('defers embeddings in ember mode instead of failing', function (): void {
    config(['taste.ai_profile' => 'ember']);
    Storage::fake('taste');

    $design = emberModeDesignWithFold();

    $service = app(EmbeddingService::class);
    expect($service->isDeferred())->toBeTrue()
        ->and($service->embed($design))->toBeEmpty();

    expect(fn () => app(EmbeddingsClient::class)->embedText('hello', 'embed_text'))
        ->toThrow(EmbeddingsException::class, 'deferred');

    dispatch_sync(new EmbedDesignJob($design->id, 'all', true));

    expect($design->embeddings()->count())->toBe(0);
});

it('skips the embed pipeline step in ember mode', function (): void {
    config(['taste.ai_profile' => 'ember']);
    Queue::fake();

    $design = Design::factory()->processing()->create();

    app(CurationPipeline::class)->rerunStep('embed', $design);

    Queue::assertNothingPushed();
});

it('hashes screenshots perceptually and measures Hamming distance', function (): void {
    $pixels = [];
    for ($i = 0; $i < 144 * 90; $i++) {
        $pixels[] = [200, 200, 200];
    }

    $hash = MeasurementService::perceptualHash($pixels, 144, 90);

    expect($hash)->toHaveLength(16)
        ->and(MeasurementService::perceptualHashDistance($hash, $hash))->toBe(0)
        ->and(MeasurementService::perceptualHashDistance($hash, '0000000000000000'))->not->toBeNull()
        ->and(MeasurementService::perceptualHashDistance($hash, 'not-a-hash'))->toBeNull();
});

it('marks near-identical folds as perceptual-hash duplicates without embedding or quality AI', function (): void {
    config(['taste.ai_profile' => 'ember']);
    Storage::fake('taste');

    $original = Design::factory()->create([
        'url' => 'https://hash-original.example.test',
        'status' => DesignStatus::Published->value,
    ]);
    $originalCap = DesignCapture::factory()->for($original)->create([
        'measured' => ['perceptual_hash' => 'ffffffffffffffff'],
    ]);
    $original->forceFill(['current_capture_id' => $originalCap->id])->save();

    $candidate = emberModeDesignWithFold(
        ['url' => 'https://hash-copy.example.test'],
        'ffffffffffffffff',
    );

    $result = app(QualityGateService::class)->evaluate($candidate);

    expect($result->status)->toBe(DesignStatus::Duplicate)
        ->and($result->duplicate_of_id)->toBe($original->id)
        ->and($result->quality['dedupe_reason'] ?? null)->toBe('perceptual_hash')
        ->and($result->quality['dedupe_hash_distance'] ?? null)->toBe(0);
});

it('falls back to tag similarity when no image embeddings exist', function (): void {
    config(['taste.ai_profile' => 'ember']);
    $this->seed(TaxonomyV1Seeder::class);

    $version = (int) (TaxonomyAttribute::query()->max('version') ?? 1);

    $makeTagged = static function (string $url, float $minimalProb) use ($version): Design {
        $design = Design::factory()->create(['url' => $url]);
        DesignCapture::factory()->for($design)->create();

        DesignAttribute::query()->create([
            'design_id' => $design->id,
            'attribute_key' => 'visual_style',
            'taxonomy_version' => $version,
            'source' => AttributeSource::Ai->value,
            'value' => $minimalProb >= 0.5 ? 'minimal' : 'editorial',
            'distribution' => $minimalProb >= 0.5
                ? ['minimal' => $minimalProb, 'editorial' => 1.0 - $minimalProb]
                : ['minimal' => $minimalProb, 'editorial' => 1.0 - $minimalProb],
            'confidence' => 0.8,
            'model' => 'muse-ember-1.1',
        ]);

        return $design->fresh();
    };

    $target = $makeTagged('https://tags-target.example.test', 0.9);
    $same = $makeTagged('https://tags-same.example.test', 0.88);
    $different = $makeTagged('https://tags-different.example.test', 0.05);

    $similar = app(EmbeddingMatrixService::class)->similarTo($target, 5);
    $ids = array_map(static fn (array $item): string => $item['design']->id, $similar);
    $kinds = array_map(static fn (array $item): string => $item['similarity_kind'] ?? '', $similar);

    expect($ids)->toContain($same->id)
        ->and($kinds)->toContain('tags');

    $sameSimilarity = $similar[array_search($same->id, $ids, true)]['similarity'] ?? null;
    $differentSimilarity = $similar[array_search($different->id, $ids, true)]['similarity'] ?? null;

    if ($differentSimilarity !== null) {
        expect($sameSimilarity)->toBeGreaterThan($differentSimilarity);
    }
});

it('reports the clone check as skipped (not failed) in ember mode', function (): void {
    config(['taste.ai_profile' => 'ember']);

    $generation = new Generation;
    $generation->forceFill([
        'id' => 'gen-ember-test',
        'project_id' => 'proj-ember-test',
    ]);

    $result = app(CloneCheckService::class)->check($generation, '/nonexistent/fold.png', ['ref-1', 'ref-2']);

    expect($result['status'])->toBe('skipped')
        ->and($result['passed'])->toBeFalse()
        ->and($result['warnings'][0])->toContain('Skipped: no embeddings')
        ->and($result['checks']['reference_embeddings']['skipped'])->toBeTrue()
        ->and($result['completed_comparisons'])->toBe(0);
});

it('does not let DB settings override ember tiers while budgets still sync', function (): void {
    config(['taste.ai_profile' => 'ember']);

    $admin = User::query()->create([
        'name' => 'Admin',
        'email' => fake()->unique()->safeEmail(),
        'password' => 'StrongPass#2026!',
    ]);
    $admin->assignRole('admin');

    $payload = [
        ...TasteSettings::configDefaults(),
        'cheap_provider' => 'openrouter',
        'cheap_model' => 'meta/muse-ember',
        'profile_provider' => 'openrouter',
        'profile_model' => 'anthropic/claude-sonnet-5.5',
        'create_provider' => 'openrouter',
        'create_model' => 'anthropic/claude-opus-5.5',
        'budget_global_daily_usd' => 35.50,
    ];

    $this->actingAs($admin)
        ->put('/admin/settings/taste', $payload)
        ->assertRedirect();

    expect(config('taste.tiers.cheap.provider'))->toBe('meta')
        ->and(config('taste.tiers.cheap.model'))->toBe('muse-ember-1.1')
        ->and(config('taste.tiers.cheap.fallbacks'))->toBe([])
        ->and(config('taste.tiers.profile.provider'))->toBe('meta')
        ->and(config('taste.tiers.create.provider'))->toBe('meta')
        ->and(config('taste.budgets.global_daily_usd'))->toBe(35.5);
});
