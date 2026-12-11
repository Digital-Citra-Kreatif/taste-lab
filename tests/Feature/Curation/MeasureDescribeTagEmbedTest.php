<?php

declare(strict_types=1);

use App\Enums\Taste\AttributeSource;
use App\Enums\Taste\EmbeddingKind;
use App\Models\Taste\Design;
use App\Models\Taste\DesignAttribute;
use App\Models\Taste\DesignCapture;
use App\Models\Taste\DesignEmbedding;
use App\Models\Taste\TaxonomyAttribute;
use Database\Seeders\TaxonomyV1Seeder;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use TasteLab\Ai\Models\AiCall;
use TasteLab\Curation\Jobs\DescribeDesignJob;
use TasteLab\Curation\Jobs\EmbedDesignJob;
use TasteLab\Curation\Jobs\MeasureDesignJob;
use TasteLab\Curation\Jobs\TagDesignJob;
use TasteLab\Decisions\Exceptions\DecisionHttpException;
use TasteLab\Decisions\Facades\Decisions;
use TasteLab\Decisions\Requests\DecisionRequest;

function createCapturedDesign(string $html = '', array $branding = []): Design
{
    Storage::fake('taste');
    $disk = Storage::disk('taste');

    $design = Design::factory()->processing()->create([
        'headline_summary' => null,
        'description' => null,
    ]);

    $captureId = 'cap-test-'.strtolower($design->id);
    $baseDir = "captures/{$design->id}/{$captureId}";

    $img = imagecreatetruecolor(1440, 900);
    $cream = imagecolorallocate($img, 245, 241, 234);
    $ink = imagecolorallocate($img, 20, 20, 22);
    imagefilledrectangle($img, 0, 0, 1439, 899, $cream);
    imagefilledrectangle($img, 80, 120, 620, 520, $ink);
    ob_start();
    imagepng($img);
    $foldPng = (string) ob_get_clean();
    ob_start();
    imagewebp($img, null, 82);
    $foldWebp = (string) ob_get_clean();
    imagedestroy($img);

    $fullImg = imagecreatetruecolor(1440, 3200);
    $fullBg = imagecolorallocate($fullImg, 245, 241, 234);
    imagefilledrectangle($fullImg, 0, 0, 1439, 3199, $fullBg);
    ob_start();
    imagewebp($fullImg, null, 82);
    $fullWebp = (string) ob_get_clean();
    imagedestroy($fullImg);

    $disk->put("{$baseDir}/fold.png", $foldPng);
    $disk->put("{$baseDir}/fold.webp", $foldWebp);
    $disk->put("{$baseDir}/full.webp", $fullWebp);
    $disk->put("{$baseDir}/thumb.webp", $foldWebp);
    $disk->put("{$baseDir}/raw.html.gz", (string) gzencode($html !== '' ? $html : '<html><body><header>H</header><section>S1</section><section>S2</section><footer>F</footer></body></html>', 6));

    $capture = DesignCapture::query()->create([
        'id' => $captureId,
        'design_id' => $design->id,
        'captured_at' => now(),
        'fold_path' => "{$baseDir}/fold.webp",
        'full_path' => "{$baseDir}/full.webp",
        'thumb_path' => "{$baseDir}/thumb.webp",
        'blurhash' => 'L6PZfSi_.AyE_3t7t7R**0o#DgR4',
        'html_path' => "{$baseDir}/raw.html.gz",
        'branding' => $branding !== [] ? $branding : [
            'brandName' => 'Test Studio',
            'colors' => ['background' => '#F5F1EA', 'primary' => '#141416'],
            'typography' => [
                'fontFamilies' => ['heading' => 'Instrument Serif', 'primary' => 'Inter'],
                'fontSizes' => ['h1' => '72px', 'body' => '16px'],
            ],
        ],
        'firecrawl_meta' => [
            'fold_png_path' => "{$baseDir}/fold.png",
            'full_size' => [1440, 3200],
        ],
    ]);

    $design->forceFill(['current_capture_id' => $capture->id])->save();

    return $design->fresh();
}

it('measures all 11 m_* attributes deterministically, calls Decisions for unknown fonts, and is idempotent', function (): void {
    $this->seed(TaxonomyV1Seeder::class);

    $html = <<<'HTML'
<!doctype html>
<html>
<head>
<style>
  body { font-family: 'Inter', sans-serif; font-size: 16px; }
  h1 { font-family: 'BespokeFoundryDisplay', serif; font-size: 64px; }
</style>
<script src="https://cdn.example.test/gsap.min.js"></script>
</head>
<body><header>Nav</header><section>One</section><section>Two</section><footer>End</footer></body>
</html>
HTML;

    $design = createCapturedDesign($html, [
        'typography' => [
            'fontFamilies' => ['primary' => 'Inter', 'heading' => 'BespokeFoundryDisplay'],
            'fontSizes' => ['h1' => '64px', 'body' => '16px'],
        ],
    ]);

    Decisions::fake(function (DecisionRequest $request) {
        expect($request->questions)->toHaveKey('font_category');

        return [
            'answers' => [
                'font_category' => [
                    'type' => 'choice',
                    'choice' => 'serif',
                    'probabilities' => ['serif' => 0.88, 'sans' => 0.06, 'mono' => 0.02, 'display' => 0.04],
                    'confidence' => 0.88,
                ],
            ],
            'usage' => ['input_tokens' => 50, 'output_tokens' => 0, 'cost' => 0.00002],
        ];
    });

    dispatch_sync(new MeasureDesignJob($design->id));
    dispatch_sync(new MeasureDesignJob($design->id));

    Decisions::assertSentCount(2); // 1 unknown font per measure run

    $measuredRows = DesignAttribute::query()
        ->where('design_id', $design->id)
        ->where('source', AttributeSource::Measured->value)
        ->get()
        ->keyBy('attribute_key');

    expect($measuredRows)->toHaveCount(11)
        ->and((int) $measuredRows['m_font_count']->value)->toBe(2)
        ->and((float) $measuredRows['m_serif_share']->value)->toBe(0.5)
        ->and((float) $measuredRows['m_type_ratio']->value)->toBe(4.0)
        ->and((int) $measuredRows['m_page_length']->value)->toBe(3200)
        ->and((int) $measuredRows['m_section_count']->value)->toBe(4)
        ->and((int) $measuredRows['m_motion_libs']->value)->toBe(1);
});

it('describes a design on the cheap tier, caches by capture + model, and is idempotent', function (): void {
    config([
        'taste.providers.meta.key' => 'meta-test-key',
        'taste.providers.meta.url' => 'https://api.meta.test/v1',
    ]);

    $design = createCapturedDesign();

    Http::fake([
        'https://api.meta.test/v1/chat/completions' => Http::response([
            'model' => 'muse-ember-1.1',
            'choices' => [[
                'message' => [
                    'role' => 'assistant',
                    'content' => json_encode([
                        'headline_summary' => 'Asymmetric split composition on warm off-white canvas with high-contrast dark block.',
                        'description' => 'The above-the-fold composition divides a warm off-white surface against an ink-dark rectangular block positioned on the left. Display serif headings establish strong editorial scale above concise sans body text. Minimal navigation sits along the top edge with ample negative space across the remaining canvas, projecting a calm, disciplined visual rhythm without drop shadows, gradients, or decorative borders.',
                    ], JSON_THROW_ON_ERROR),
                ],
                'finish_reason' => 'stop',
            ]],
            'usage' => ['prompt_tokens' => 300, 'completion_tokens' => 85, 'cost' => 0.00012],
        ], 200),
    ]);

    dispatch_sync(new DescribeDesignJob($design->id));
    dispatch_sync(new DescribeDesignJob($design->id));

    $design->refresh();
    expect($design->headline_summary)->toContain('Asymmetric split composition')
        ->and($design->description)->toContain('warm off-white surface')
        ->and(AiCall::query()->where('task', 'describe')->count())->toBe(1);
});

it('tags all choice, score, and tag attributes with per-style Noul disambiguation, chunking fallback, and preserves manual overrides', function (): void {
    $this->seed(TaxonomyV1Seeder::class);

    // Confirm tightened minimal criteria was seeded
    $visualStyle = TaxonomyAttribute::query()->where('key', 'visual_style')->firstOrFail();
    expect($visualStyle->jev_criteria['minimal'])->toContain('ONLY select Minimal when NO more specific style');

    $design = createCapturedDesign();
    $design->forceFill([
        'headline_summary' => 'Modular grid page with crisp hairline rules.',
        'description' => 'Structured layout with tight typographic alignment and 1px cell borders.',
    ])->save();

    // Seed a manual override that must never be overwritten by AI tagging
    DesignAttribute::query()->create([
        'design_id' => $design->id,
        'capture_id' => $design->current_capture_id,
        'attribute_key' => 'color_mode',
        'taxonomy_version' => 1,
        'source' => AttributeSource::Manual->value,
        'distribution' => ['light' => 1.0],
        'value' => 'light',
        'confidence' => 1.0,
    ]);

    $seenChunkSizes = [];
    $callCount = 0;

    Decisions::fake(function (DecisionRequest $request) use (&$seenChunkSizes, &$callCount) {
        $callCount++;
        $seenChunkSizes[] = count($request->questions);

        // First oversized batch triggers 413 so chunking path is exercised
        if ($callCount === 1 && count($request->questions) > 20) {
            throw new DecisionHttpException('Payload too large', 413, 'typesafe/jev-1.14');
        }

        $answers = [];
        foreach ($request->questions as $name => $question) {
            $type = $question->type();
            if ($type === 'choice') {
                $options = $question->optionKeys();
                // Simulate weak 'minimal' Choice on visual_style while Noul strongly prefers swiss_grid
                $chosen = $name === 'visual_style' ? 'minimal' : ($name === 'industry' ? 'agency_studio' : $options[0]);
                $probs = [];
                foreach ($options as $opt) {
                    $probs[$opt] = $opt === $chosen ? 0.42 : round(0.58 / max(1, count($options) - 1), 4);
                }
                $answers[$name] = [
                    'type' => 'choice',
                    'choice' => $chosen,
                    'probabilities' => $probs,
                    'confidence' => 0.42,
                ];
            } elseif ($type === 'score') {
                $answers[$name] = [
                    'type' => 'score',
                    'score' => 2.25, // 0-indexed -> 3.25 on 1..5 scale
                    'probabilities' => ['0' => 0.05, '1' => 0.15, '2' => 0.45, '3' => 0.25, '4' => 0.10],
                    'confidence' => 0.45,
                ];
            } else {
                $p = match ($name) {
                    'visual_style_is_swiss_grid' => 0.84,
                    'visual_style_is_minimal' => 0.32,
                    default => 0.15,
                };
                $answers[$name] = [
                    'type' => 'noul',
                    'noul' => $p,
                ];
            }
        }

        return [
            'answers' => $answers,
            'usage' => ['input_tokens' => 90, 'output_tokens' => 0, 'cost' => 0.00004],
        ];
    });

    dispatch_sync(new TagDesignJob($design->id));
    // Idempotent re-run
    dispatch_sync(new TagDesignJob($design->id));

    expect($seenChunkSizes[0])->toBe(45); // 33 non-measured taxonomy attrs + 12 per-style Noul questions

    $aiAttrs = DesignAttribute::query()
        ->where('design_id', $design->id)
        ->where('taxonomy_version', 1)
        ->where('source', AttributeSource::Ai->value)
        ->get()
        ->keyBy('attribute_key');

    // All 33 non-measured attributes persisted without duplication
    expect($aiAttrs)->toHaveCount(33)
        ->and($aiAttrs['visual_style']->value)->toBe('swiss_grid') // Disambiguated from weak minimal by per-style Noul
        ->and((float) $aiAttrs['density']->value)->toBe(3.25) // 0-indexed 2.25 -> 1..5 scale 3.25
        ->and(array_keys($aiAttrs['density']->distribution))->toEqualCanonicalizing(['1', '2', '3', '4', '5'])
        ->and($design->fresh()?->industry)->toBe('agency_studio');

    // Manual override row remains intact
    expect(DesignAttribute::query()
        ->where('design_id', $design->id)
        ->where('attribute_key', 'color_mode')
        ->where('source', AttributeSource::Manual->value)
        ->exists())->toBeTrue();

    // Per-style Noul probabilities stored on capture
    expect($design->currentCapture?->fresh()?->measured['visual_style_noul']['swiss_grid'] ?? null)->toBe(0.84);
});

it('embeds fold image and description text into packed float32 BLOBs and is idempotent', function (): void {
    config([
        'taste.providers.openrouter.key' => 'or-test-key',
        'taste.providers.openrouter.url' => 'https://openrouter.test/api/v1',
        'taste.embeddings.model' => 'google/gemini-embedding-2',
    ]);

    $design = createCapturedDesign();
    $design->forceFill([
        'headline_summary' => 'Clean editorial grid layout.',
        'description' => 'Warm serif headlines over generous light canvas.',
    ])->save();

    $embedCalls = 0;
    Http::fake(function (Request $request) use (&$embedCalls) {
        $embedCalls++;
        $isImage = is_array($request['input'] ?? null);
        $vector = $isImage ? [0.8, 0.6, 0.0, 0.0] : [0.1, 0.2, 0.9, 0.3];

        return Http::response([
            'model' => 'google/gemini-embedding-2',
            'data' => [['embedding' => $vector]],
            'usage' => ['prompt_tokens' => 40, 'total_tokens' => 40, 'cost' => 0.00001],
        ], 200);
    });

    dispatch_sync(new EmbedDesignJob($design->id));
    // Re-running skips existing capture+model embeddings
    dispatch_sync(new EmbedDesignJob($design->id));

    expect($embedCalls)->toBe(2);

    $embeddings = DesignEmbedding::query()->where('design_id', $design->id)->get()->keyBy('kind');
    expect($embeddings)->toHaveCount(2)
        ->and($embeddings[EmbeddingKind::Image->value]->dims)->toBe(4)
        ->and($embeddings[EmbeddingKind::Text->value]->dims)->toBe(4)
        ->and($embeddings[EmbeddingKind::Image->value]->toVector()->toArray())->toEqualWithDelta([0.8, 0.6, 0.0, 0.0], 0.0001);
});
