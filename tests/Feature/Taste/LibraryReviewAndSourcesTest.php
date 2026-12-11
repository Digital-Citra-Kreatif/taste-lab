<?php

declare(strict_types=1);

use App\Enums\Taste\CrawlRunStatus;
use App\Enums\Taste\DesignStatus;
use App\Enums\Taste\SourceKind;
use App\Models\Taste\CrawlRun;
use App\Models\Taste\Design;
use App\Models\Taste\Source;
use App\Models\User;
use Database\Seeders\TaxonomyV1Seeder;
use Inertia\Testing\AssertableInertia as Assert;
use TasteLab\Curation\Contracts\CurationActions;

function makeAdminForReview(): User
{
    $user = User::query()->create([
        'name' => 'Library Admin',
        'email' => fake()->unique()->safeEmail(),
        'password' => 'StrongPass#2026!',
    ]);
    $user->assignRole('admin');

    return $user;
}

it('processes review queue decisions: approve, reject, and mark duplicate', function () {
    app(TaxonomyV1Seeder::class)->run();
    $admin = makeAdminForReview();

    $original = Design::factory()->create(['status' => DesignStatus::Published, 'site_name' => 'Original Site']);
    $toApprove = Design::factory()->inReview()->withCaptureAndAttributes()->create(['site_name' => 'Approve Me']);
    $toReject = Design::factory()->inReview()->withCaptureAndAttributes()->create(['site_name' => 'Reject Me']);
    $toDup = Design::factory()->inReview()->withCaptureAndAttributes()->create(['site_name' => 'Dup Me']);

    $this->actingAs($admin)
        ->get('/admin/taste/library/review-queue')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Taste/Library/ReviewQueue', false)
            ->where('totalCount', 3)
        );

    // Approve
    $this->actingAs($admin)
        ->post("/admin/taste/library/review-queue/{$toApprove->id}/decide", [
            'action' => 'approve',
            'notes' => 'Looks sharp.',
        ])
        ->assertRedirect('/admin/taste/library/review-queue');

    expect($toApprove->fresh()->status)->toBe(DesignStatus::Published)
        ->and($toApprove->fresh()->notes)->toBe('Looks sharp.');

    // Reject
    $this->actingAs($admin)
        ->post("/admin/taste/library/review-queue/{$toReject->id}/decide", [
            'action' => 'reject',
        ])
        ->assertRedirect('/admin/taste/library/review-queue');

    expect($toReject->fresh()->status)->toBe(DesignStatus::Rejected);

    // Duplicate validation (cannot mark duplicate of self)
    $this->actingAs($admin)
        ->post("/admin/taste/library/review-queue/{$toDup->id}/decide", [
            'action' => 'duplicate',
            'duplicate_of_id' => $toDup->id,
        ])
        ->assertSessionHasErrors('duplicate_of_id');

    // Mark duplicate of original
    $this->actingAs($admin)
        ->post("/admin/taste/library/review-queue/{$toDup->id}/decide", [
            'action' => 'duplicate',
            'duplicate_of_id' => $original->id,
        ])
        ->assertRedirect('/admin/taste/library/review-queue');

    expect($toDup->fresh()->status)->toBe(DesignStatus::Duplicate)
        ->and($toDup->fresh()->duplicate_of_id)->toBe($original->id);
});

it('supports CRUD on sources, crawl run history, and crawl triggers', function () {
    app(TaxonomyV1Seeder::class)->run();
    $admin = makeAdminForReview();

    $spy = new class implements CurationActions
    {
        /** @var list<string> */
        public array $crawledSourceIds = [];

        public function rerunStep(array $designIds, string $step): void {}

        public function triggerSourceCrawl(Source $source): ?CrawlRun
        {
            $this->crawledSourceIds[] = $source->id;

            return null;
        }

        public function fillCoverageGap(string $dimension, string $option, ?string $label = null): ?CrawlRun
        {
            return null;
        }

        public function enqueuePendingDesigns(array $designIds): void {}
    };
    app()->instance(CurationActions::class, $spy);

    // Create source
    $this->actingAs($admin)
        ->post('/admin/taste/library/sources', [
            'name' => 'Siteinspire',
            'kind' => SourceKind::Gallery->value,
            'active' => true,
            'config' => ['url' => 'https://siteinspire.com', 'max_pages' => 4],
        ])
        ->assertRedirect();

    $source = Source::query()->where('name', 'Siteinspire')->firstOrFail();
    expect($source->kind)->toBe(SourceKind::Gallery)
        ->and($source->config['url'])->toBe('https://siteinspire.com');

    // Seed crawl run
    CrawlRun::factory()->for($source)->create([
        'status' => CrawlRunStatus::Completed,
        'stats' => ['urls_found' => 25, 'queued' => 20, 'skipped_existing' => 5],
    ]);

    $this->actingAs($admin)
        ->get('/admin/taste/library/sources')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Taste/Library/Sources', false)
            ->has('sources', 1)
            ->has('crawlRuns.data', 1)
        );

    // Trigger crawl
    $this->actingAs($admin)
        ->post("/admin/taste/library/sources/{$source->id}/crawl")
        ->assertRedirect();

    expect($spy->crawledSourceIds)->toBe([$source->id]);

    // Update source
    $this->actingAs($admin)
        ->put("/admin/taste/library/sources/{$source->id}", [
            'name' => 'Siteinspire Updated',
            'kind' => SourceKind::Gallery->value,
            'active' => false,
            'config' => ['url' => 'https://siteinspire.com', 'max_pages' => 10],
        ])
        ->assertRedirect();

    expect($source->fresh()->name)->toBe('Siteinspire Updated')
        ->and($source->fresh()->active)->toBeFalse();

    // Delete source
    $this->actingAs($admin)
        ->delete("/admin/taste/library/sources/{$source->id}")
        ->assertRedirect();

    expect(Source::query()->find($source->id))->toBeNull();
});

it('normalizes and deduplicates single or bulk manual URL pastes into pending designs', function () {
    app(TaxonomyV1Seeder::class)->run();
    $admin = makeAdminForReview();

    Design::factory()->create([
        'url' => 'https://already-exists.example.test',
    ]);

    $spy = new class implements CurationActions
    {
        /** @var list<string> */
        public array $enqueued = [];

        public function rerunStep(array $designIds, string $step): void {}

        public function triggerSourceCrawl(Source $source): ?CrawlRun
        {
            return null;
        }

        public function fillCoverageGap(string $dimension, string $option, ?string $label = null): ?CrawlRun
        {
            return null;
        }

        public function enqueuePendingDesigns(array $designIds): void
        {
            $this->enqueued = array_merge($this->enqueued, $designIds);
        }
    };
    app()->instance(CurationActions::class, $spy);

    $bulkInput = implode("\n", [
        'HTTPS://Already-Exists.Example.Test/',
        'https://fresh-one.example.test/',
        'https://fresh-one.example.test',
        'http://fresh-two.example.test:80/work',
        'not-a-valid-url',
    ]);

    $this->actingAs($admin)
        ->post('/admin/taste/library/manual-urls', [
            'urls' => $bulkInput,
            'industry' => 'agency_studio',
        ])
        ->assertRedirect();

    $freshOne = Design::query()->where('url', 'https://fresh-one.example.test')->first();
    $freshTwo = Design::query()->where('url', 'http://fresh-two.example.test/work')->first();

    expect($freshOne)->not->toBeNull()
        ->and($freshOne->status)->toBe(DesignStatus::Pending)
        ->and($freshOne->source_kind)->toBe(SourceKind::Manual)
        ->and($freshOne->industry)->toBe('agency_studio')
        ->and($freshTwo)->not->toBeNull()
        ->and($spy->enqueued)->toEqualCanonicalizing([$freshOne->id, $freshTwo->id]);
});
