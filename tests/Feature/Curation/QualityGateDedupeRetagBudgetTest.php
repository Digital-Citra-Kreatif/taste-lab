<?php

declare(strict_types=1);

use App\Enums\Taste\AttributeSource;
use App\Enums\Taste\DesignStatus;
use App\Enums\Taste\EmbeddingKind;
use App\Models\Taste\Design;
use App\Models\Taste\DesignAttribute;
use App\Models\Taste\DesignCapture;
use App\Models\Taste\DesignEmbedding;
use App\Models\Taste\TaxonomyAttribute;
use App\Models\User;
use App\Support\Taste\EmbeddingVector;
use Database\Seeders\TaxonomyV1Seeder;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use TasteLab\Ai\Models\AiCall;
use TasteLab\Ai\Notifications\BudgetExceededNotification;
use TasteLab\Curation\Jobs\DescribeDesignJob;
use TasteLab\Curation\Jobs\QualityGateAndDedupeJob;
use TasteLab\Curation\Services\CurationPipeline;
use TasteLab\Decisions\Facades\Decisions;
use TasteLab\Decisions\Requests\DecisionRequest;

function makeDesignWithFoldPng(array $attrs = []): Design
{
    Storage::fake('taste');
    $disk = Storage::disk('taste');

    $design = Design::factory()->processing()->create($attrs);
    $captureId = 'cap-qg-'.strtolower($design->id);
    $dir = "captures/{$design->id}/{$captureId}";

    $img = imagecreatetruecolor(1440, 900);
    $bg = imagecolorallocate($img, 240, 240, 240);
    imagefilledrectangle($img, 0, 0, 1439, 899, $bg);
    ob_start();
    imagepng($img);
    $png = (string) ob_get_clean();
    imagedestroy($img);

    $disk->put("{$dir}/fold.png", $png);
    $disk->put("{$dir}/fold.webp", $png);

    $capture = DesignCapture::query()->create([
        'id' => $captureId,
        'design_id' => $design->id,
        'captured_at' => now(),
        'fold_path' => "{$dir}/fold.webp",
        'firecrawl_meta' => ['fold_png_path' => "{$dir}/fold.png"],
    ]);

    $design->forceFill(['current_capture_id' => $capture->id])->save();

    return $design->fresh();
}

it('routes quality gate outcomes to published, review, and rejected based on config thresholds', function (
    float $finished,
    float $obstructed,
    float $highQuality,
    DesignStatus $expectedStatus,
): void {
    $design = makeDesignWithFoldPng([
        'headline_summary' => null,
        'description' => null,
    ]);

    Decisions::fake([
        'answers' => [
            'is_finished_site' => ['type' => 'noul', 'noul' => $finished],
            'obstructed' => ['type' => 'noul', 'noul' => $obstructed],
            'is_high_quality' => ['type' => 'noul', 'noul' => $highQuality],
        ],
        'usage' => ['input_tokens' => 40, 'output_tokens' => 0, 'cost' => 0.00002],
    ]);

    dispatch_sync(new QualityGateAndDedupeJob($design->id));

    $design->refresh();
    expect($design->status)->toBe($expectedStatus)
        ->and($design->quality['is_finished_site'])->toBe($finished)
        ->and($design->quality['obstructed'])->toBe($obstructed)
        ->and($design->quality['is_high_quality'])->toBe($highQuality);
})->with([
    'meets all publish thresholds' => [0.92, 0.10, 0.78, DesignStatus::Published],
    'between thresholds goes to review' => [0.88, 0.45, 0.65, DesignStatus::Review],
    'low quality below review goes to rejected' => [0.90, 0.10, 0.20, DesignStatus::Rejected],
    'unfinished site goes to rejected' => [0.35, 0.05, 0.40, DesignStatus::Rejected],
]);

it('marks near-identical image embeddings (>= 0.97 cosine) as duplicate_of without calling quality gate AI', function (): void {
    $model = (string) config('taste.embeddings.model', 'google/gemini-embedding-2');

    $original = Design::factory()->create(['url' => 'https://original.example.test']);
    $originalCap = DesignCapture::factory()->for($original)->create();
    $original->forceFill(['current_capture_id' => $originalCap->id])->save();

    $vec = EmbeddingVector::fromArray([1.0, 0.0, 0.0, 0.0])->normalized();
    DesignEmbedding::query()->create([
        'design_id' => $original->id,
        'capture_id' => $originalCap->id,
        'kind' => EmbeddingKind::Image->value,
        'model' => $model,
        'dims' => 4,
        'vector' => $vec->toBinary(),
    ]);

    $candidate = makeDesignWithFoldPng(['url' => 'https://mirror.example.test']);
    $nearVec = EmbeddingVector::fromArray([0.999, 0.02, 0.0, 0.0])->normalized();
    DesignEmbedding::query()->create([
        'design_id' => $candidate->id,
        'capture_id' => $candidate->current_capture_id,
        'kind' => EmbeddingKind::Image->value,
        'model' => $model,
        'dims' => 4,
        'vector' => $nearVec->toBinary(),
    ]);

    Decisions::fake();

    dispatch_sync(new QualityGateAndDedupeJob($candidate->id));

    $candidate->refresh();
    expect($candidate->status)->toBe(DesignStatus::Duplicate)
        ->and($candidate->duplicate_of_id)->toBe($original->id)
        ->and($candidate->quality['dedupe_reason'])->toBe('embedding_cosine');

    Decisions::assertNothingSent();
});

it('re-tags only affected attributes on taxonomy version change and carries unchanged attributes forward', function (): void {
    $this->seed(TaxonomyV1Seeder::class);

    $design = makeDesignWithFoldPng(['status' => DesignStatus::Published]);

    // Seed v1 AI attribute rows for all non-measured v1 attributes
    $v1Attrs = TaxonomyAttribute::query()->forVersion(1)->where('kind', '!=', 'measured')->get();
    foreach ($v1Attrs as $attr) {
        DesignAttribute::query()->create([
            'design_id' => $design->id,
            'capture_id' => $design->current_capture_id,
            'attribute_key' => $attr->key,
            'taxonomy_version' => 1,
            'source' => AttributeSource::Ai->value,
            'distribution' => ['yes' => 0.5, 'no' => 0.5],
            'value' => $attr->key === 'visual_style' ? 'minimal' : '0.5',
            'confidence' => 0.5,
            'model' => 'typesafe/jev-1.14',
        ]);
    }

    // Create taxonomy v2: modify visual_style criteria, add motion_feel, keep all other 32 non-measured attrs identical
    foreach ($v1Attrs as $attr) {
        $clone = $attr->replicate();
        $clone->version = 2;
        if ($attr->key === 'visual_style') {
            $clone->jev_instructions = 'Updated v2 visual style instructions';
        }
        $clone->save();
    }

    TaxonomyAttribute::query()->create([
        'key' => 'motion_feel',
        'version' => 2,
        'group' => 'Detail',
        'kind' => 'tag',
        'label' => 'Motion feel',
        'jev_instructions' => 'Does the page look motion-led?',
        'jev_criteria' => ['yes' => 'Yes', 'no' => 'No'],
        'in_preference_model' => true,
        'core' => false,
        'sort' => 999,
    ]);

    $askedKeys = [];
    Decisions::fake(function (DecisionRequest $request) use (&$askedKeys) {
        $askedKeys = array_keys($request->questions);
        $answers = [];
        foreach ($request->questions as $name => $q) {
            if ($q->type() === 'choice') {
                $answers[$name] = [
                    'type' => 'choice',
                    'choice' => 'editorial',
                    'probabilities' => ['editorial' => 0.85, 'minimal' => 0.15],
                    'confidence' => 0.85,
                ];
            } else {
                $answers[$name] = ['type' => 'noul', 'noul' => 0.72];
            }
        }

        return [
            'answers' => $answers,
            'usage' => ['input_tokens' => 45, 'output_tokens' => 0, 'cost' => 0.00003],
        ];
    });

    $this->artisan('taste:retag --from-version=1 --to-version=2 --sync')->assertExitCode(0);
    // Second run should make zero Decisions calls because v2 rows already exist
    $this->artisan('taste:retag --from-version=1 --to-version=2 --sync')->assertExitCode(0);

    Decisions::assertSentCount(1);
    expect($askedKeys)->toContain('visual_style', 'motion_feel')
        ->and($askedKeys)->not->toContain('layout', 'density', 'color_mode', 'mood_calm');

    $v2Rows = DesignAttribute::query()
        ->where('design_id', $design->id)
        ->where('taxonomy_version', 2)
        ->get()
        ->keyBy('attribute_key');

    expect($v2Rows)->toHaveCount(34)
        ->and($v2Rows['visual_style']->value)->toBe('editorial')
        ->and($v2Rows['motion_feel']->value)->toBe('0.7200')
        ->and($v2Rows['layout']->value)->toBe('0.5'); // carried forward from v1
});

it('pauses queued curation jobs when curation budget cap is reached and sends no AI calls', function (): void {
    Notification::fake();
    Http::fake();

    config(['taste.budgets.curation_monthly_usd' => 1.00]);

    $admin = User::factory()->create();
    $admin->assignRole('admin');

    AiCall::query()->create([
        'task' => 'describe',
        'scope' => 'curation',
        'tier' => 'cheap',
        'provider' => 'meta',
        'model' => 'muse-ember-1.1',
        'attempt' => 1,
        'success' => true,
        'cost_usd' => 1.25,
        'latency_ms' => 100,
    ]);

    $design = makeDesignWithFoldPng([
        'headline_summary' => null,
        'description' => null,
    ]);

    config(['queue.default' => 'database']);

    DescribeDesignJob::dispatch($design->id);

    expect(\Illuminate\Support\Facades\DB::table('jobs')->count())->toBe(1);

    $this->artisan('queue:work', ['--once' => true])->assertExitCode(0);

    // Released back into the queue with a delay rather than executed or deleted
    expect(\Illuminate\Support\Facades\DB::table('jobs')->count())->toBe(1)
        ->and($design->fresh()?->description)->toBeNull();
    Http::assertNothingSent();
    Notification::assertSentTo($admin, BudgetExceededNotification::class);
});

it('runs taste:reembed and taste:pipeline:rerun commands with progress', function (): void {
    config([
        'taste.providers.openrouter.key' => 'or-test-key',
        'taste.providers.openrouter.url' => 'https://openrouter.test/api/v1',
        'taste.embeddings.model' => 'google/gemini-embedding-2',
    ]);

    $design = makeDesignWithFoldPng([
        'status' => DesignStatus::Published,
        'headline_summary' => 'Minimal grid page.',
        'description' => 'Spacious monochrome layout.',
    ]);

    Http::fake([
        'https://openrouter.test/api/v1/embeddings' => Http::response([
            'model' => 'google/gemini-embedding-2',
            'data' => [['embedding' => [0.5, 0.5, 0.5, 0.5]]],
            'usage' => ['prompt_tokens' => 25, 'total_tokens' => 25, 'cost' => 0.00001],
        ], 200),
    ]);

    $this->artisan('taste:reembed')->assertExitCode(0);

    expect(DesignEmbedding::query()->where('design_id', $design->id)->count())->toBe(2);

    $this->artisan('taste:pipeline:rerun', [
        'step' => 'embed',
        'design' => $design->id,
        '--sync' => true,
    ])->assertExitCode(0);
});
