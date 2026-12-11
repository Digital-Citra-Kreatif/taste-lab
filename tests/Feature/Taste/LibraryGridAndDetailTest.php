<?php

declare(strict_types=1);

use App\Enums\Taste\AttributeSource;
use App\Enums\Taste\DesignStatus;
use App\Enums\Taste\EmbeddingKind;
use App\Enums\Taste\SourceKind;
use App\Enums\Taste\SwipeVerdict;
use App\Models\Taste\CrawlRun;
use App\Models\Taste\Design;
use App\Models\Taste\DesignAttribute;
use App\Models\Taste\DesignCapture;
use App\Models\Taste\DesignEmbedding;
use App\Models\Taste\EvaluationSession;
use App\Models\Taste\Project;
use App\Models\Taste\Source;
use App\Models\Taste\Swipe;
use App\Models\User;
use App\Support\Taste\EmbeddingVector;
use Database\Seeders\TaxonomyV1Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use TasteLab\Curation\Contracts\CurationActions;
use TasteLab\Library\Services\EmbeddingMatrixService;

function makeLibraryUser(string $role): User
{
    $user = User::query()->create([
        'name' => ucfirst($role).' Tester',
        'email' => fake()->unique()->safeEmail(),
        'password' => 'StrongPass#2026!',
    ]);
    $user->assignRole($role);

    return $user;
}

function seedTaxonomy(): void
{
    app(TaxonomyV1Seeder::class)->run();
}

it('enforces viewer, designer, and admin permissions across library endpoints', function () {
    seedTaxonomy();
    $design = Design::factory()->withCaptureAndAttributes()->create();
    $capture = $design->currentCapture;
    $source = Source::factory()->create();

    $viewer = makeLibraryUser('viewer');
    $designer = makeLibraryUser('designer');
    $admin = makeLibraryUser('admin');

    // Viewer cannot access any library or taxonomy routes.
    $this->actingAs($viewer)->get('/admin/taste/library')->assertForbidden();
    $this->actingAs($viewer)->get("/admin/taste/library/designs/{$design->id}")->assertForbidden();
    $this->actingAs($viewer)->get('/admin/taste/library/coverage')->assertForbidden();
    $this->actingAs($viewer)->get('/admin/taste/library/review-queue')->assertForbidden();
    $this->actingAs($viewer)->get('/admin/taste/library/sources')->assertForbidden();
    $this->actingAs($viewer)->get('/admin/taste/taxonomy')->assertForbidden();
    $this->actingAs($viewer)->get("/admin/taste/library/captures/{$capture->id}/fold")->assertForbidden();

    // Designer can read library, detail, coverage, and captures, but cannot manage or view admin-only pages.
    $this->actingAs($designer)->get('/admin/taste/library')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Taste/Library/Index', false)->where('canManage', false));
    $this->actingAs($designer)->get("/admin/taste/library/designs/{$design->id}")->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Taste/Library/Show', false)->where('canManage', false));
    $this->actingAs($designer)->get('/admin/taste/library/coverage')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Taste/Library/Coverage', false)->where('canManage', false));
    $this->actingAs($designer)->get("/admin/taste/library/captures/{$capture->id}/fold")->assertOk();
    $this->actingAs($designer)->get('/admin/taste/library/designs-search?q=example')->assertOk();

    $this->actingAs($designer)->get('/admin/taste/library/review-queue')->assertForbidden();
    $this->actingAs($designer)->get('/admin/taste/library/sources')->assertForbidden();
    $this->actingAs($designer)->get('/admin/taste/taxonomy')->assertForbidden();
    $this->actingAs($designer)->post('/admin/taste/library/bulk-status', [
        'design_ids' => [$design->id],
        'status' => 'rejected',
    ])->assertForbidden();
    $this->actingAs($designer)->put("/admin/taste/library/designs/{$design->id}/overrides", [
        'attribute_key' => 'visual_style',
        'value' => 'editorial',
    ])->assertForbidden();
    $this->actingAs($designer)->post('/admin/taste/library/manual-urls', [
        'urls' => 'https://new-site.example.test',
    ])->assertForbidden();
    $this->actingAs($designer)->post('/admin/taste/library/coverage/fill-gap', [
        'dimension' => 'visual_style',
        'option' => 'brutalist',
    ])->assertForbidden();
    $this->actingAs($designer)->post("/admin/taste/library/sources/{$source->id}/crawl")->assertForbidden();

    // Admin has full read & manage access.
    $this->actingAs($admin)->get('/admin/taste/library')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('canManage', true));
    $this->actingAs($admin)->get("/admin/taste/library/designs/{$design->id}")->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('canManage', true));
});

it('filters the library grid by taxonomy attributes, status, source, quality, and date with manual override precedence', function () {
    seedTaxonomy();
    $admin = makeLibraryUser('admin');

    $gallery = Source::factory()->create(['name' => 'Godly Feed', 'kind' => SourceKind::Gallery]);
    $own = Source::factory()->own()->create(['name' => 'Own Portfolio']);

    // Design A: AI says minimal, manual override says brutalist, high density (4.5), high ornament_gradients (0.90), tall page (8200px).
    $designA = Design::factory()->create([
        'site_name' => 'Alpha Brutal Studio',
        'url' => 'https://alpha-brutal.example.test',
        'source_id' => $gallery->id,
        'source_kind' => SourceKind::Gallery,
        'status' => DesignStatus::Published,
        'industry' => 'agency_studio',
        'quality' => ['is_finished_site' => 0.95, 'obstructed' => 0.05, 'is_high_quality' => 0.92],
    ]);
    $capA = DesignCapture::factory()->for($designA)->create([
        'captured_at' => now()->subDays(2),
    ]);
    $designA->update(['current_capture_id' => $capA->id]);

    DesignAttribute::factory()->create([
        'design_id' => $designA->id,
        'capture_id' => $capA->id,
        'attribute_key' => 'visual_style',
        'source' => AttributeSource::Ai,
        'value' => 'minimal',
        'distribution' => ['minimal' => 0.8, 'brutalist' => 0.2],
    ]);
    DesignAttribute::factory()->manual()->create([
        'design_id' => $designA->id,
        'capture_id' => $capA->id,
        'attribute_key' => 'visual_style',
        'value' => 'brutalist',
        'distribution' => ['brutalist' => 1.0],
    ]);
    DesignAttribute::factory()->create([
        'design_id' => $designA->id,
        'capture_id' => $capA->id,
        'attribute_key' => 'density',
        'source' => AttributeSource::Ai,
        'value' => '4.50',
        'distribution' => ['4' => 0.5, '5' => 0.5],
    ]);
    DesignAttribute::factory()->create([
        'design_id' => $designA->id,
        'capture_id' => $capA->id,
        'attribute_key' => 'ornament_gradients',
        'source' => AttributeSource::Ai,
        'value' => '0.90',
        'distribution' => ['yes' => 0.9, 'no' => 0.1],
    ]);
    DesignAttribute::factory()->measured('m_page_length', '8200')->create([
        'design_id' => $designA->id,
        'capture_id' => $capA->id,
    ]);

    // Design B: AI minimal, low density (1.5), low ornament_gradients (0.15), short page (1800px), older capture.
    $designB = Design::factory()->create([
        'site_name' => 'Beta Minimal Press',
        'url' => 'https://beta-minimal.example.test',
        'source_id' => $own->id,
        'source_kind' => SourceKind::Own,
        'status' => DesignStatus::Review,
        'industry' => 'media_publishing',
        'quality' => ['is_finished_site' => 0.88, 'obstructed' => 0.40, 'is_high_quality' => 0.62],
    ]);
    $capB = DesignCapture::factory()->for($designB)->create([
        'captured_at' => now()->subDays(40),
    ]);
    $designB->update(['current_capture_id' => $capB->id]);

    DesignAttribute::factory()->create([
        'design_id' => $designB->id,
        'capture_id' => $capB->id,
        'attribute_key' => 'visual_style',
        'source' => AttributeSource::Ai,
        'value' => 'minimal',
        'distribution' => ['minimal' => 0.9],
    ]);
    DesignAttribute::factory()->create([
        'design_id' => $designB->id,
        'capture_id' => $capB->id,
        'attribute_key' => 'density',
        'source' => AttributeSource::Ai,
        'value' => '1.50',
        'distribution' => ['1' => 0.5, '2' => 0.5],
    ]);
    DesignAttribute::factory()->create([
        'design_id' => $designB->id,
        'capture_id' => $capB->id,
        'attribute_key' => 'ornament_gradients',
        'source' => AttributeSource::Ai,
        'value' => '0.15',
        'distribution' => ['yes' => 0.15, 'no' => 0.85],
    ]);
    DesignAttribute::factory()->measured('m_page_length', '1800')->create([
        'design_id' => $designB->id,
        'capture_id' => $capB->id,
    ]);

    // Filtering by AI's overwritten value `minimal` must NOT return Design A (manual override wins!).
    $this->actingAs($admin)
        ->get('/admin/taste/library?attrs[visual_style][value]=minimal')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('designs.data', 1)
            ->where('designs.data.0.id', $designB->id)
        );

    // Filtering by `brutalist` MUST return Design A.
    $this->actingAs($admin)
        ->get('/admin/taste/library?attrs[visual_style][value]=brutalist')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('designs.data', 1)
            ->where('designs.data.0.id', $designA->id)
            ->where('designs.data.0.has_manual_overrides', true)
        );

    // Score range + tag probability threshold + measured numeric range (ensuring numeric cast works for 8200 vs 1800).
    $this->actingAs($admin)
        ->get('/admin/taste/library?attrs[density][min]=4&attrs[density][max]=5&attrs[ornament_gradients][min_probability]=0.75&attrs[m_page_length][min]=5000')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('designs.data', 1)
            ->where('designs.data.0.id', $designA->id)
        );

    // Status, source, quality, and captured date filter.
    $from = now()->subDays(5)->toDateString();
    $this->actingAs($admin)
        ->get("/admin/taste/library?status=published&source_id={$gallery->id}&min_quality=0.85&captured_from={$from}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('designs.data', 1)
            ->where('designs.data.0.id', $designA->id)
        );
});

it('runs bulk status updates and bulk pipeline reruns via CurationActions', function () {
    seedTaxonomy();
    $admin = makeLibraryUser('admin');
    $designs = Design::factory()->count(3)->create(['status' => DesignStatus::Review]);

    $spy = new class implements CurationActions
    {
        /** @var list<array{ids: list<string>, step: string}> */
        public array $reruns = [];

        public function rerunStep(array $designIds, string $step): void
        {
            $this->reruns[] = ['ids' => $designIds, 'step' => $step];
        }

        public function triggerSourceCrawl(Source $source): ?CrawlRun
        {
            return null;
        }

        public function fillCoverageGap(string $dimension, string $option, ?string $label = null): ?CrawlRun
        {
            return null;
        }

        public function enqueuePendingDesigns(array $designIds): void {}
    };
    app()->instance(CurationActions::class, $spy);

    $ids = $designs->pluck('id')->all();

    $this->actingAs($admin)
        ->post('/admin/taste/library/bulk-status', [
            'design_ids' => $ids,
            'status' => 'published',
        ])
        ->assertRedirect();

    expect(Design::query()->whereIn('id', $ids)->where('status', DesignStatus::Published->value)->count())->toBe(3);

    $this->actingAs($admin)
        ->post('/admin/taste/library/bulk-rerun', [
            'design_ids' => $ids,
            'step' => 'tag',
        ])
        ->assertRedirect();

    expect($spy->reruns)->toHaveCount(1)
        ->and($spy->reruns[0]['step'])->toBe('tag')
        ->and($spy->reruns[0]['ids'])->toEqualCanonicalizing($ids);
});

it('displays design detail with similar designs, swipe stats, capture history, and manual overrides', function () {
    seedTaxonomy();
    $admin = makeLibraryUser('admin');

    $target = Design::factory()->create([
        'site_name' => 'Target Editorial',
        'industry' => 'media_publishing',
    ]);
    $oldCap = DesignCapture::factory()->for($target)->create(['captured_at' => now()->subMonths(6)]);
    $curCap = DesignCapture::factory()->for($target)->create(['captured_at' => now()->subDay()]);
    $target->update(['current_capture_id' => $curCap->id]);

    DesignAttribute::factory()->create([
        'design_id' => $target->id,
        'capture_id' => $curCap->id,
        'attribute_key' => 'visual_style',
        'source' => AttributeSource::Ai,
        'value' => 'minimal',
        'distribution' => ['minimal' => 0.72, 'editorial' => 0.28],
    ]);

    // Similar design vs orthogonal design using EmbeddingVector.
    $closeDesign = Design::factory()->create(['site_name' => 'Close Match']);
    $closeCap = DesignCapture::factory()->for($closeDesign)->create();
    $closeDesign->update(['current_capture_id' => $closeCap->id]);

    $farDesign = Design::factory()->create(['site_name' => 'Far Match']);
    $farCap = DesignCapture::factory()->for($farDesign)->create();
    $farDesign->update(['current_capture_id' => $farCap->id]);

    DesignEmbedding::query()->create([
        'design_id' => $target->id,
        'capture_id' => $curCap->id,
        'kind' => EmbeddingKind::Image,
        'model' => 'google/gemini-embedding-2',
        'dims' => 4,
        'vector' => EmbeddingVector::fromArray([1.0, 0.0, 0.0, 0.0])->toBinary(),
    ]);
    DesignEmbedding::query()->create([
        'design_id' => $closeDesign->id,
        'capture_id' => $closeCap->id,
        'kind' => EmbeddingKind::Image,
        'model' => 'google/gemini-embedding-2',
        'dims' => 4,
        'vector' => EmbeddingVector::fromArray([0.9, 0.1, 0.0, 0.0])->toBinary(),
    ]);
    DesignEmbedding::query()->create([
        'design_id' => $farDesign->id,
        'capture_id' => $farCap->id,
        'kind' => EmbeddingKind::Image,
        'model' => 'google/gemini-embedding-2',
        'dims' => 4,
        'vector' => EmbeddingVector::fromArray([0.0, 0.0, 1.0, 0.0])->toBinary(),
    ]);

    app(EmbeddingMatrixService::class)->invalidate();

    // Swipe stats across two projects (plus one undone swipe that must be excluded).
    $project1 = Project::factory()->create(['name' => 'Brand Refresh']);
    $session1 = EvaluationSession::factory()->for($project1)->create();
    Swipe::factory()->create([
        'session_id' => $session1->id,
        'design_id' => $target->id,
        'verdict' => SwipeVerdict::SuperLike,
        'chips' => ['Typography', 'Mood'],
        'dwell_ms' => 4200,
    ]);
    $project2 = Project::factory()->create(['name' => 'Marketing Hub']);
    $session2 = EvaluationSession::factory()->for($project2)->create();
    Swipe::factory()->create([
        'session_id' => $session2->id,
        'design_id' => $target->id,
        'verdict' => SwipeVerdict::Dislike,
        'chips' => ['Too busy'],
        'dwell_ms' => 1800,
    ]);
    Swipe::factory()->undone()->create([
        'session_id' => $session2->id,
        'design_id' => $target->id,
        'verdict' => SwipeVerdict::Like,
    ]);

    $this->actingAs($admin)
        ->get("/admin/taste/library/designs/{$target->id}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Taste/Library/Show', false)
            ->where('design.id', $target->id)
            ->has('captureHistory', 2)
            ->where('similarDesigns.0.id', $closeDesign->id)
            ->where('swipeStats.total_swipes', 2)
            ->where('swipeStats.project_count', 2)
            ->where('swipeStats.verdict_counts.super_like', 1)
            ->where('swipeStats.verdict_counts.dislike', 1)
            ->where('swipeStats.avg_dwell_ms', 3000)
        );

    // Save manual override and verify it wins over AI.
    $this->actingAs($admin)
        ->put("/admin/taste/library/designs/{$target->id}/overrides", [
            'attribute_key' => 'visual_style',
            'value' => 'editorial',
        ])
        ->assertRedirect();

    $this->actingAs($admin)
        ->get("/admin/taste/library/designs/{$target->id}")
        ->assertOk()
        ->assertInertia(function (Assert $page): void {
            $attrs = $page->toArray()['props']['attributes'];
            $vs = collect($attrs)->firstWhere('key', 'visual_style');
            expect($vs['effective_source'])->toBe('manual')
                ->and($vs['effective_value'])->toBe('editorial')
                ->and($vs['ai']['value'])->toBe('minimal');
        });

    // Clear manual override and verify fallback to AI.
    $this->actingAs($admin)
        ->delete("/admin/taste/library/designs/{$target->id}/overrides/visual_style")
        ->assertRedirect();

    $this->actingAs($admin)
        ->get("/admin/taste/library/designs/{$target->id}")
        ->assertOk()
        ->assertInertia(function (Assert $page): void {
            $attrs = $page->toArray()['props']['attributes'];
            $vs = collect($attrs)->firstWhere('key', 'visual_style');
            expect($vs['effective_source'])->toBe('ai')
                ->and($vs['effective_value'])->toBe('minimal');
        });

    // Capture preview serves stored image if present or SVG fallback otherwise.
    Storage::fake('taste');
    Storage::disk('taste')->put($curCap->fold_path, 'fake-webp-bytes');
    $this->actingAs($admin)
        ->get("/admin/taste/library/captures/{$curCap->id}/fold")
        ->assertOk()
        ->assertHeader('Content-Type', 'image/webp');

    $this->actingAs($admin)
        ->get("/admin/taste/library/captures/{$curCap->id}/mobile")
        ->assertOk()
        ->assertHeader('Content-Type', 'image/svg+xml; charset=UTF-8');
});

it('paginates and filters 3,000 designs with constant bounded queries', function () {
    seedTaxonomy();
    $admin = makeLibraryUser('admin');
    $source = Source::factory()->create();
    $now = now()->toDateTimeString();

    $designRows = [];
    $attrRows = [];
    for ($i = 0; $i < 3000; $i++) {
        $id = (string) Str::ulid();
        $designRows[] = [
            'id' => $id,
            'url' => "https://scale-{$i}.example.test",
            'site_name' => "Scale Site {$i}",
            'source_id' => $source->id,
            'source_kind' => SourceKind::Gallery->value,
            'status' => DesignStatus::Published->value,
            'industry' => 'saas_devtools',
            'quality' => json_encode(['is_finished_site' => 0.95, 'obstructed' => 0.05, 'is_high_quality' => 0.85]),
            'created_at' => $now,
            'updated_at' => $now,
        ];
        $attrRows[] = [
            'id' => (string) Str::ulid(),
            'design_id' => $id,
            'capture_id' => null,
            'attribute_key' => 'visual_style',
            'taxonomy_version' => 1,
            'source' => AttributeSource::Ai->value,
            'distribution' => json_encode(['minimal' => 0.8, 'editorial' => 0.2]),
            'value' => $i % 10 === 0 ? 'editorial' : 'minimal',
            'confidence' => 0.8,
            'model' => 'typesafe/jev-1.14',
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    foreach (array_chunk($designRows, 500) as $chunk) {
        DB::table('taste_designs')->insert($chunk);
    }
    foreach (array_chunk($attrRows, 500) as $chunk) {
        DB::table('taste_design_attributes')->insert($chunk);
    }

    DB::flushQueryLog();
    DB::enableQueryLog();
    $started = microtime(true);

    $this->actingAs($admin)
        ->get('/admin/taste/library?status=published&attrs[visual_style][value]=editorial&per_page=24')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('designs.total', 300)
            ->has('designs.data', 24)
        );

    $elapsedMs = (microtime(true) - $started) * 1000;
    $queryCount = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($queryCount)->toBeLessThan(20)
        ->and($elapsedMs)->toBeLessThan(2000.0);
});
