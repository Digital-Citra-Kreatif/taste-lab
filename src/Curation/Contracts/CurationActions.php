<?php

declare(strict_types=1);

namespace TasteLab\Curation\Contracts;

use App\Models\Taste\CrawlRun;
use App\Models\Taste\Source;
use TasteLab\Curation\NullCurationActions;

/**
 * Contract for triggering W6 curation pipeline actions from the Library admin.
 *
 * Bound to {@see NullCurationActions} by default until W6
 * provides the real queued job dispatcher implementation.
 */
interface CurationActions
{
    public const string STEP_CAPTURE = 'capture';

    public const string STEP_MEASURE = 'measure';

    public const string STEP_DESCRIBE = 'describe';

    public const string STEP_TAG = 'tag';

    public const string STEP_EMBED = 'embed';

    public const string STEP_QUALITY_GATE = 'quality_gate';

    public const string STEP_ALL = 'all';

    /** @var list<string> */
    public const array VALID_STEPS = [
        self::STEP_ALL,
        self::STEP_CAPTURE,
        self::STEP_MEASURE,
        self::STEP_DESCRIBE,
        self::STEP_TAG,
        self::STEP_EMBED,
        self::STEP_QUALITY_GATE,
    ];

    /**
     * Dispatch a pipeline step (or full pipeline) for the given design ULIDs.
     *
     * @param  list<string>  $designIds
     */
    public function rerunStep(array $designIds, string $step): void;

    /**
     * Trigger a crawl run for the given source (gallery, own, manual, or search).
     */
    public function triggerSourceCrawl(Source $source): ?CrawlRun;

    /**
     * Trigger a search-source crawl to fill a coverage gap (SPEC §6.8).
     */
    public function fillCoverageGap(string $dimension, string $option, ?string $label = null): ?CrawlRun;

    /**
     * Enqueue newly added manual pending designs into the curation pipeline.
     *
     * @param  list<string>  $designIds
     */
    public function enqueuePendingDesigns(array $designIds): void;
}
