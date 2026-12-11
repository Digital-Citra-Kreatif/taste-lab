<?php

declare(strict_types=1);

use App\Enums\Taste\CrawlRunStatus;
use App\Enums\Taste\SourceKind;
use App\Models\Taste\CrawlRun;
use App\Models\Taste\Design;
use App\Models\Taste\Source;
use Database\Seeders\TaxonomyV1Seeder;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Queue;
use TasteLab\Curation\Contracts\CurationActions;
use TasteLab\Curation\CurationActionsDispatcher;
use TasteLab\Curation\Jobs\CaptureDesignJob;
use TasteLab\Curation\Jobs\DescribeDesignJob;
use TasteLab\Curation\Jobs\DiscoverSourceJob;
use TasteLab\Curation\Jobs\EmbedDesignJob;
use TasteLab\Curation\Jobs\MeasureDesignJob;
use TasteLab\Curation\Jobs\QualityGateAndDedupeJob;
use TasteLab\Curation\Jobs\TagDesignJob;

it('binds CurationActions to CurationActionsDispatcher and dispatches queued jobs', function (): void {
    $this->seed(TaxonomyV1Seeder::class);

    $resolved = app(CurationActions::class);
    expect($resolved)->toBeInstanceOf(CurationActionsDispatcher::class);

    Queue::fake();
    Bus::fake();

    $design = Design::factory()->pending()->create();
    $source = Source::factory()->create(['kind' => SourceKind::Gallery]);

    $resolved->rerunStep([$design->id], CurationActions::STEP_QUALITY_GATE);
    Bus::assertDispatched(QualityGateAndDedupeJob::class, fn (QualityGateAndDedupeJob $job): bool => $job->designId === $design->id);

    $resolved->enqueuePendingDesigns([$design->id]);
    Bus::assertChained([
        CaptureDesignJob::class,
        MeasureDesignJob::class,
        DescribeDesignJob::class,
        TagDesignJob::class,
        EmbedDesignJob::class,
        QualityGateAndDedupeJob::class,
    ]);

    $crawlRun = $resolved->triggerSourceCrawl($source);
    expect($crawlRun)->toBeInstanceOf(CrawlRun::class)
        ->and($crawlRun->status)->toBe(CrawlRunStatus::Pending);
    Bus::assertDispatched(DiscoverSourceJob::class, fn (DiscoverSourceJob $job): bool => $job->sourceId === $source->id && $job->crawlRunId === $crawlRun->id);

    $gapRun = $resolved->fillCoverageGap('visual_style', 'brutalist', 'Brutalist');
    expect($gapRun)->toBeInstanceOf(CrawlRun::class)
        ->and(Source::query()->where('name', 'Gap Fill: visual_style=brutalist')->where('kind', SourceKind::Search->value)->exists())->toBeTrue();
});
