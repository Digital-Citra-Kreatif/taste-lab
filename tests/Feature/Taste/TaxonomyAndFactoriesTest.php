<?php

declare(strict_types=1);

use App\Enums\Taste\AttributeKind;
use App\Models\Taste\CrawlRun;
use App\Models\Taste\Design;
use App\Models\Taste\DesignAttribute;
use App\Models\Taste\DesignCapture;
use App\Models\Taste\DesignEmbedding;
use App\Models\Taste\EvaluationSession;
use App\Models\Taste\Generation;
use App\Models\Taste\Profile;
use App\Models\Taste\Project;
use App\Models\Taste\Setting;
use App\Models\Taste\Source;
use App\Models\Taste\Swipe;
use App\Models\Taste\TaxonomyAttribute;
use Database\Seeders\TaxonomyV1Seeder;

it('seeds the full SPEC 6.3 taxonomy v1 attribute set idempotently', function () {
    $this->seed(TaxonomyV1Seeder::class);
    $this->seed(TaxonomyV1Seeder::class);

    $attributes = TaxonomyAttribute::query()->forVersion(1)->ordered()->get();

    $expectedKeys = [
        'visual_style',
        'layout',
        'density',
        'whitespace',
        'color_mode',
        'color_temperature',
        'saturation',
        'contrast',
        'type_primary',
        'type_scale',
        'imagery',
        'corners',
        'ornament_gradients',
        'ornament_drop_shadows',
        'ornament_grain_noise',
        'ornament_visible_borders',
        'ornament_icons_in_circles',
        'ornament_pill_buttons',
        'ornament_equal_card_grids',
        'ornament_stat_boxes',
        'ornament_overlapping_elements',
        'ornament_oversized_numbers',
        'mood_calm',
        'mood_bold',
        'mood_playful',
        'mood_serious',
        'mood_warm',
        'mood_premium',
        'mood_raw',
        'mood_technical',
        'mood_friendly',
        'mood_experimental',
        'industry',
        'm_palette_size',
        'm_lightness',
        'm_saturation',
        'm_contrast_ratio',
        'm_font_count',
        'm_serif_share',
        'm_type_ratio',
        'm_page_length',
        'm_section_count',
        'm_image_share',
        'm_motion_libs',
    ];

    expect($attributes)->toHaveCount(44)
        ->and($attributes->pluck('key')->all())->toEqualCanonicalizing($expectedKeys);

    $expectedCore = [
        'visual_style',
        'layout',
        'density',
        'color_mode',
        'color_temperature',
        'type_primary',
        'type_scale',
        'imagery',
    ];

    expect($attributes->where('core', true)->pluck('key')->all())->toEqualCanonicalizing($expectedCore)
        ->and($attributes->where('in_preference_model', false)->pluck('key')->all())->toBe(['industry']);

    /** @var TaxonomyAttribute $industry */
    $industry = $attributes->firstWhere('key', 'industry');
    expect($industry->options)->toHaveCount(15);

    foreach ($attributes as $attribute) {
        if ($attribute->kind === AttributeKind::Choice) {
            expect($attribute->options)->toBeArray()->not->toBeEmpty()
                ->and($attribute->jev_instructions)->toBeString()->not->toBeEmpty()
                ->and($attribute->jev_criteria)->toBeArray()
                ->and(array_keys($attribute->jev_criteria ?? []))->toEqualCanonicalizing(array_keys($attribute->options ?? []));
        }

        if ($attribute->kind === AttributeKind::Score) {
            expect($attribute->scale)->toBeArray()
                ->and($attribute->scale['min'] ?? null)->toBe(1)
                ->and($attribute->scale['max'] ?? null)->toBe(5)
                ->and($attribute->jev_instructions)->toBeString()->not->toBeEmpty()
                ->and(array_keys($attribute->jev_criteria ?? []))->toEqualCanonicalizing(['1', '2', '3', '4', '5']);
        }

        if ($attribute->kind === AttributeKind::Tag) {
            expect($attribute->jev_instructions)->toBeString()->not->toBeEmpty()
                ->and(array_keys($attribute->jev_criteria ?? []))->toEqualCanonicalizing(['yes', 'no']);
        }

        if ($attribute->kind === AttributeKind::Measured) {
            expect($attribute->scale)->toBeArray()
                ->and($attribute->scale['unit'] ?? null)->toBeString()->not->toBeEmpty()
                ->and($attribute->jev_instructions)->toBeNull();
        }
    }
});

it('provides realistic factories for every taste model including rich design and session helpers', function () {
    $source = Source::factory()->create();
    $crawlRun = CrawlRun::factory()->create();
    $design = Design::factory()->withCaptureAndAttributes(16)->create();
    $taxonomyAttr = TaxonomyAttribute::factory()->create();
    $designAttr = DesignAttribute::factory()->create();
    $embedding = DesignEmbedding::factory()->create();
    $project = Project::factory()->create();
    $session = EvaluationSession::factory()->withSwipes(5)->create();
    $profile = Profile::factory()->create();
    $generation = Generation::factory()->create();
    $swipe = Swipe::factory()->create();
    $setting = Setting::factory()->create();

    expect($source->exists)->toBeTrue()
        ->and($crawlRun->exists)->toBeTrue()
        ->and($design->currentCapture)->not->toBeNull()
        ->and($design->attributes)->toHaveCount(44)
        ->and($design->embeddings)->toHaveCount(2)
        ->and($taxonomyAttr->exists)->toBeTrue()
        ->and($designAttr->exists)->toBeTrue()
        ->and($embedding->toVector()->dims())->toBe(16)
        ->and($project->exists)->toBeTrue()
        ->and($session->swipes)->toHaveCount(5)
        ->and($profile->exists)->toBeTrue()
        ->and($generation->exists)->toBeTrue()
        ->and($swipe->exists)->toBeTrue()
        ->and($setting->exists)->toBeTrue()
        ->and(DesignCapture::query()->count())->toBeGreaterThanOrEqual(1);
});
