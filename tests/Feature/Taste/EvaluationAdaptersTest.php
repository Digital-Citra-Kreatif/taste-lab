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
use App\Services\Taste\Evaluation\DesignItem;
use App\Services\Taste\Evaluation\EngineSettingsFactory;
use App\Services\Taste\Evaluation\FeatureSpaceBuilder;
use App\Services\Taste\Evaluation\LibraryStatsRepository;
use App\Support\Taste\EmbeddingVector;
use Database\Seeders\TaxonomyV1Seeder;

beforeEach(function (): void {
    $this->seed(TaxonomyV1Seeder::class);
});

it('builds a stable FeatureSpace from taste_taxonomy_attributes excluding non-model attributes', function () {
    $builder = app(FeatureSpaceBuilder::class);
    $space = $builder->build(1);

    expect($space->attribute('industry'))->not->toBeNull()
        ->and($space->attribute('industry')?->inModel)->toBeFalse()
        ->and($space->indexOf('industry:saas_devtools'))->toBeNull()
        ->and($space->indexOf('visual_style:editorial'))->not->toBeNull()
        ->and($space->indexOf('density'))->not->toBeNull()
        ->and($space->indexOf('ornament_gradients'))->not->toBeNull()
        ->and($space->indexOf('m_palette_size'))->not->toBeNull()
        ->and($space->indexOf('_bias'))->not->toBeNull()
        ->and($space->hash())->toBe($builder->build(1)->hash());
});

it('adapts a Design with current capture, taxonomy version, manual overrides winning, and image embedding', function () {
    // Seed two published designs so measured z-scores have non-zero variance.
    $d1 = Design::factory()->create(['status' => DesignStatus::Published, 'quality' => ['is_high_quality' => 0.91]]);
    $oldCapture = DesignCapture::factory()->for($d1)->create(['measured' => ['m_palette_size' => 2]]);
    $currentCapture = DesignCapture::factory()->for($d1)->create(['measured' => ['m_palette_size' => 5]]);
    $d1->update(['current_capture_id' => $currentCapture->id]);

    $d2 = Design::factory()->create(['status' => DesignStatus::Published]);
    $cap2 = DesignCapture::factory()->for($d2)->create(['measured' => ['m_palette_size' => 1]]);
    $d2->update(['current_capture_id' => $cap2->id]);

    // AI tag vs manual override (Manual must win over AI).
    DesignAttribute::query()->create([
        'design_id' => $d1->id,
        'capture_id' => $currentCapture->id,
        'attribute_key' => 'visual_style',
        'taxonomy_version' => 1,
        'source' => AttributeSource::Ai,
        'distribution' => ['brutalist' => 0.8, 'editorial' => 0.2],
        'value' => 'brutalist',
    ]);
    DesignAttribute::query()->create([
        'design_id' => $d1->id,
        'capture_id' => $oldCapture->id,
        'attribute_key' => 'visual_style',
        'taxonomy_version' => 1,
        'source' => AttributeSource::Manual,
        'distribution' => ['editorial' => 1.0],
        'value' => 'editorial',
    ]);

    // Score distribution -> (expected - 3) / 2
    DesignAttribute::query()->create([
        'design_id' => $d1->id,
        'capture_id' => $currentCapture->id,
        'attribute_key' => 'density',
        'taxonomy_version' => 1,
        'source' => AttributeSource::Ai,
        'distribution' => ['1' => 0.0, '2' => 0.0, '3' => 0.0, '4' => 0.5, '5' => 0.5],
        'value' => '4.5',
    ]);

    // Tag -> P(yes) - 0.5
    DesignAttribute::query()->create([
        'design_id' => $d1->id,
        'capture_id' => $currentCapture->id,
        'attribute_key' => 'ornament_gradients',
        'taxonomy_version' => 1,
        'source' => AttributeSource::Ai,
        'distribution' => ['yes' => 0.85, 'no' => 0.15],
        'value' => '0.85',
    ]);

    // Image embedding on current capture vs text embedding (text should be ignored for Item::embedding()).
    $imgVec = EmbeddingVector::fromArray([1.0, 0.0, 0.0, 0.0])->normalized();
    $txtVec = EmbeddingVector::fromArray([0.0, 1.0, 0.0, 0.0])->normalized();
    DesignEmbedding::query()->create([
        'design_id' => $d1->id,
        'capture_id' => $currentCapture->id,
        'kind' => EmbeddingKind::Image,
        'model' => 'google/gemini-embedding-2',
        'dims' => 4,
        'vector' => $imgVec->toBinary(),
    ]);
    DesignEmbedding::query()->create([
        'design_id' => $d1->id,
        'capture_id' => $currentCapture->id,
        'kind' => EmbeddingKind::Text,
        'model' => 'google/gemini-embedding-2',
        'dims' => 4,
        'vector' => $txtVec->toBinary(),
    ]);

    $space = app(FeatureSpaceBuilder::class)->build(1);
    $settings = app(EngineSettingsFactory::class)->fromSession();

    $d1->load(['currentCapture', 'attributes', 'embeddings']);
    $item = new DesignItem($d1, $space, $settings, 1);
    $vec = $item->features();

    expect($item->id())->toBe($d1->id)
        ->and($item->qualityScore())->toBe(0.91)
        ->and($vec->get('visual_style:editorial'))->toBe(1.0)
        ->and($vec->get('visual_style:brutalist'))->toBe(0.0)
        ->and($vec->get('density'))->toEqualWithDelta(0.75, 1e-6) // (4.5 - 3) / 2
        ->and($vec->get('ornament_gradients'))->toEqualWithDelta(0.35, 1e-6) // 0.85 - 0.5
        ->and($vec->get('m_palette_size'))->toEqualWithDelta($settings->measuredScale, 1e-6) // z = +1 * measuredScale
        ->and($vec->get('_bias'))->toBe(1.0)
        ->and($item->embedding())->toEqualWithDelta([1.0, 0.0, 0.0, 0.0], 1e-6);
});

it('caches library measured stats and invalidates them when designs or taxonomy change', function () {
    $d1 = Design::factory()->create(['status' => DesignStatus::Published]);
    $c1 = DesignCapture::factory()->for($d1)->create(['measured' => ['m_palette_size' => 2]]);
    $d1->update(['current_capture_id' => $c1->id]);

    $d2 = Design::factory()->create(['status' => DesignStatus::Published]);
    $c2 = DesignCapture::factory()->for($d2)->create(['measured' => ['m_palette_size' => 4]]);
    $d2->update(['current_capture_id' => $c2->id]);

    $statsRepo = app(LibraryStatsRepository::class);
    $first = $statsRepo->measuredStats(1);

    expect($first['m_palette_size']['mean'])->toEqualWithDelta(3.0, 1e-6)
        ->and($first['m_palette_size']['std'])->toEqualWithDelta(1.0, 1e-6);

    // Adding a third published design triggers automatic invalidation via Eloquent hooks.
    $d3 = Design::factory()->create(['status' => DesignStatus::Published]);
    $c3 = DesignCapture::factory()->for($d3)->create(['measured' => ['m_palette_size' => 6]]);
    $d3->update(['current_capture_id' => $c3->id]);

    $updated = $statsRepo->measuredStats(1);
    expect($updated['m_palette_size']['mean'])->toEqualWithDelta(4.0, 1e-6)
        ->and($updated['m_palette_size']['std'])->toEqualWithDelta(sqrt(8.0 / 3.0), 1e-6);

    // Adding a new taxonomy attribute version also updates FeatureSpace hash cleanly.
    TaxonomyAttribute::factory()->create(['version' => 2, 'key' => 'custom_v2_score']);
    $v2Space = app(FeatureSpaceBuilder::class)->build(2);
    expect($v2Space->indexOf('custom_v2_score'))->not->toBeNull();
});
