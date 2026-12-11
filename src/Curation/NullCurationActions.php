<?php

declare(strict_types=1);

namespace TasteLab\Curation;

use App\Models\Taste\CrawlRun;
use App\Models\Taste\Source;
use TasteLab\Curation\Contracts\CurationActions;

/**
 * Default no-op curation dispatcher used before W6 (Curator pipeline) lands.
 */
final class NullCurationActions implements CurationActions
{
    /**
     * @param  list<string>  $designIds
     */
    public function rerunStep(array $designIds, string $step): void
    {
        // W6 binds its real job-dispatching implementation here.
    }

    public function triggerSourceCrawl(Source $source): ?CrawlRun
    {
        return null;
    }

    public function fillCoverageGap(string $dimension, string $option, ?string $label = null): ?CrawlRun
    {
        return null;
    }

    /**
     * @param  list<string>  $designIds
     */
    public function enqueuePendingDesigns(array $designIds): void
    {
        // W6 binds its real job-dispatching implementation here.
    }
}
