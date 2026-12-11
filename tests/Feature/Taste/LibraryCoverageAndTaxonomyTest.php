<?php

declare(strict_types=1);

use App\Enums\Taste\AttributeSource;
use App\Enums\Taste\DesignStatus;
use App\Enums\Taste\EmbeddingKind;
use App\Models\Taste\CrawlRun;
use App\Models\Taste\Design;
use App\Models\Taste\DesignAttribute;
use App\Models\Taste\DesignCapture;
use App\Models\Taste\DesignEmbedding;
use App\Models\Taste\Source;
use App\Models\User;
use App\Support\Taste\EmbeddingVector;
use Database\Seeders\TaxonomyV1Seeder;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use TasteLab\Curation\Contracts\CurationActions;
use TasteLab\Library\Jobs\ComputeCoveragePcaJob;
use TasteLab\Library\Services\CoveragePcaService;

function makeCoverageUser(string $role): User
{
    $user = User::query()->create([
        'name' => ucfirst($role).' Coverage',
        'email' => fake()->unique()->safeEmail(),
        'password' => 'StrongPass#2026!',
    ]);
    $user->assignRole($role);

    return $user;
}

it('computes coverage counts (top option and expected probabilities) with manual override precedence and triggers fill gap', function () {
    app(TaxonomyV1Seeder::class)->run();
    config()->set('taste.curation.min_designs_per_visual_style', 2);
    config()->set('taste.curation.coverage_targets.core_option', 2);
    config()->set('taste.curation.coverage_targets.industry', 2);
    config()->set('taste.curation.coverage_targets.source', 2);

    $admin = makeCoverageUser('admin');
    $source = Source::factory()->create(['name' => 'Minimal Gallery']);

    // Two published designs; one overridden from minimal -> editorial.
    $d1 = Design::factory()->create([
        'source_id' => $source->id,
        'status' => DesignStatus::Published,
        'industry' => 'saas_devtools',
    ]);
    $c1 = DesignCapture::factory()->for($d1)->create();
    $d1->update(['current_capture_id' => $c1->id]);

    DesignAttribute::factory()->create([
        'design_id' => $d1->id,
        'capture_id' => $c1->id,
        'attribute_key' => 'visual_style',
        'source' => AttributeSource::Ai,
        'value' => 'minimal',
        'distribution' => ['minimal' => 0.70, 'editorial' => 0.30],
    ]);
    DesignEmbedding::query()->create([
        'design_id' => $d1->id,
        'capture_id' => $c1->id,
        'kind' => EmbeddingKind::Image,
        'model' => 'google/gemini-embedding-2',
        'dims' => 4,
        'vector' => EmbeddingVector::fromArray([1.0, 0.2, 0.0, 0.0])->toBinary(),
    ]);

    $d2 = Design::factory()->create([
        'source_id' => $source->id,
        'status' => DesignStatus::Published,
        'industry' => 'saas_devtools',
    ]);
    $c2 = DesignCapture::factory()->for($d2)->create();
    $d2->update(['current_capture_id' => $c2->id]);

    DesignAttribute::factory()->create([
        'design_id' => $d2->id,
        'capture_id' => $c2->id,
        'attribute_key' => 'visual_style',
        'source' => AttributeSource::Ai,
        'value' => 'minimal',
        'distribution' => ['minimal' => 0.80, 'editorial' => 0.20],
    ]);
    DesignAttribute::factory()->manual()->create([
        'design_id' => $d2->id,
        'capture_id' => $c2->id,
        'attribute_key' => 'visual_style',
        'value' => 'editorial',
        'distribution' => ['editorial' => 1.0, 'minimal' => 0.0],
    ]);
    DesignEmbedding::query()->create([
        'design_id' => $d2->id,
        'capture_id' => $c2->id,
        'kind' => EmbeddingKind::Image,
        'model' => 'google/gemini-embedding-2',
        'dims' => 4,
        'vector' => EmbeddingVector::fromArray([0.0, 1.0, 0.4, 0.0])->toBinary(),
    ]);

    // Draft/review design must not count toward published coverage.
    Design::factory()->inReview()->create(['source_id' => $source->id, 'industry' => 'saas_devtools']);

    app(CoveragePcaService::class)->invalidate();

    $this->actingAs($admin)
        ->get('/admin/taste/library/coverage')
        ->assertOk()
        ->assertInertia(function (Assert $page): void {
            $page->component('Taste/Library/Coverage', false)
                ->where('coverage.published_total', 2)
                ->where('pca.count', 2);

            $props = $page->toArray()['props'];
            $vs = collect($props['coverage']['core_attributes'])->firstWhere('key', 'visual_style');
            $minimalRow = collect($vs['options'])->firstWhere('option', 'minimal');
            $editorialRow = collect($vs['options'])->firstWhere('option', 'editorial');
            $brutalistRow = collect($vs['options'])->firstWhere('option', 'brutalist');

            // d1 AI minimal (0.7) + d2 manual editorial (1.0, 0.0 minimal).
            expect($minimalRow['top_count'])->toBe(1)
                ->and($minimalRow['expected_count'])->toBe(0.7)
                ->and($minimalRow['is_gap'])->toBeTrue()
                ->and($editorialRow['top_count'])->toBe(1)
                ->and($editorialRow['expected_count'])->toBe(1.3)
                ->and($brutalistRow['top_count'])->toBe(0)
                ->and($brutalistRow['is_gap'])->toBeTrue();

            $saasRow = collect($props['coverage']['industries'])->firstWhere('option', 'saas_devtools');
            expect($saasRow['top_count'])->toBe(2)
                ->and($saasRow['is_gap'])->toBeFalse();

            // PCA points reflect manual override for d2 (`editorial`).
            $pcaD2 = collect($props['pca']['points'])->firstWhere('visual_style', 'editorial');
            expect($pcaD2)->not->toBeNull();
        });

    // Test fill-gap calls CurationActions.
    $spy = new class implements CurationActions
    {
        /** @var list<array{dimension: string, option: string, label: ?string}> */
        public array $gaps = [];

        public function rerunStep(array $designIds, string $step): void {}

        public function triggerSourceCrawl(Source $source): ?CrawlRun
        {
            return null;
        }

        public function fillCoverageGap(string $dimension, string $option, ?string $label = null): ?CrawlRun
        {
            $this->gaps[] = ['dimension' => $dimension, 'option' => $option, 'label' => $label];

            return null;
        }

        public function enqueuePendingDesigns(array $designIds): void {}
    };
    app()->instance(CurationActions::class, $spy);

    $this->actingAs($admin)
        ->post('/admin/taste/library/coverage/fill-gap', [
            'dimension' => 'visual_style',
            'option' => 'brutalist',
            'label' => 'Brutalist',
        ])
        ->assertRedirect();

    expect($spy->gaps)->toBe([[
        'dimension' => 'visual_style',
        'option' => 'brutalist',
        'label' => 'Brutalist',
    ]]);

    // Test recompute-pca dispatches queued job.
    Queue::fake();
    $this->actingAs($admin)
        ->post('/admin/taste/library/coverage/recompute-pca')
        ->assertRedirect();
    Queue::assertPushed(ComputeCoveragePcaJob::class);
});

it('renders the read-only taxonomy page for admin with all v1 attributes', function () {
    app(TaxonomyV1Seeder::class)->run();
    $admin = makeCoverageUser('admin');

    $this->actingAs($admin)
        ->get('/admin/taste/taxonomy')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Taste/Taxonomy/Index', false)
            ->where('currentVersion', 1)
            ->where('activeVersion', 1)
            ->has('attributes', 44)
        );
});
