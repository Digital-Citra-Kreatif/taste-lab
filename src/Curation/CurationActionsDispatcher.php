<?php

declare(strict_types=1);

namespace TasteLab\Curation;

use App\Enums\Taste\CrawlRunStatus;
use App\Models\Taste\CrawlRun;
use App\Models\Taste\Design;
use App\Models\Taste\Source;
use TasteLab\Curation\Contracts\CurationActions;
use TasteLab\Curation\Jobs\DiscoverSourceJob;
use TasteLab\Curation\Services\CurationPipeline;

/**
 * Bridges W7's Library admin actions contract to the queued W6 curation pipeline.
 */
final class CurationActionsDispatcher implements CurationActions
{
    public function __construct(
        private readonly CurationPipeline $pipeline,
    ) {}

    /**
     * @param  list<string>  $designIds
     */
    public function rerunStep(array $designIds, string $step): void
    {
        if ($designIds === []) {
            return;
        }

        $force = in_array($step, [
            CurationActions::STEP_CAPTURE,
            CurationActions::STEP_DESCRIBE,
            CurationActions::STEP_EMBED,
        ], true);

        foreach (Design::query()->whereIn('id', $designIds)->cursor() as $design) {
            $this->pipeline->rerunStep($step, $design, force: $force, sync: false);
        }
    }

    public function triggerSourceCrawl(Source $source): CrawlRun
    {
        $run = CrawlRun::query()->create([
            'source_id' => $source->id,
            'status' => CrawlRunStatus::Pending,
            'stats' => [],
        ]);

        DiscoverSourceJob::dispatch(
            sourceId: $source->id,
            crawlRunId: $run->id,
        );

        return $run;
    }

    public function fillCoverageGap(string $dimension, string $option, ?string $label = null): CrawlRun
    {
        $source = $this->pipeline->upsertGapSource(
            attributeKey: $dimension,
            optionKey: $option,
            label: $label,
        );

        return $this->triggerSourceCrawl($source);
    }

    /**
     * @param  list<string>  $designIds
     */
    public function enqueuePendingDesigns(array $designIds): void
    {
        if ($designIds === []) {
            return;
        }

        foreach (Design::query()->whereIn('id', $designIds)->cursor() as $design) {
            $this->pipeline->dispatchPipeline($design, sync: false);
        }
    }
}
