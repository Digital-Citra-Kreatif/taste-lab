<?php

declare(strict_types=1);

namespace TasteLab\Curation;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use TasteLab\Curation\Console\CaptureCommand;
use TasteLab\Curation\Console\CurateCommand;
use TasteLab\Curation\Console\ReembedCommand;
use TasteLab\Curation\Console\RerunPipelineCommand;
use TasteLab\Curation\Console\RetagCommand;
use TasteLab\Curation\Contracts\CurationActions;
use TasteLab\Curation\Data\FontLookup;
use TasteLab\Curation\Firecrawl\FirecrawlClient;
use TasteLab\Curation\Services\CaptureService;
use TasteLab\Curation\Services\CurationPipeline;
use TasteLab\Curation\Services\DescriptionService;
use TasteLab\Curation\Services\DiscoveryService;
use TasteLab\Curation\Services\EmbeddingService;
use TasteLab\Curation\Services\ImageProcessor;
use TasteLab\Curation\Services\MeasurementService;
use TasteLab\Curation\Services\QualityGateService;
use TasteLab\Curation\Services\SimilarityIndex;
use TasteLab\Curation\Services\TaggingService;

final class TasteCurationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(FontLookup::class);
        $this->app->singleton(ImageProcessor::class);
        $this->app->singleton(SimilarityIndex::class);
        $this->app->singleton(FirecrawlClient::class);
        $this->app->singleton(DiscoveryService::class);
        $this->app->singleton(CaptureService::class);
        $this->app->singleton(MeasurementService::class);
        $this->app->singleton(DescriptionService::class);
        $this->app->singleton(TaggingService::class);
        $this->app->singleton(EmbeddingService::class);
        $this->app->singleton(QualityGateService::class);
        $this->app->singleton(CurationPipeline::class);
        $this->app->singleton(CurationActions::class, CurationActionsDispatcher::class);
    }

    public function boot(): void
    {
        // Captures: at most ~8 Firecrawl scrapes per minute, globally.
        // Combined with the dedicated single-worker `captures` queue this
        // guarantees Firecrawl is never hit concurrently.
        RateLimiter::for('firecrawl-captures', static fn (): Limit => Limit::perMinute(
            max(1, (int) config('taste.curation.capture_rate_per_minute', 8))
        )->by('firecrawl-captures'));

        if ($this->app->runningInConsole()) {
            $this->commands([
                CurateCommand::class,
                CaptureCommand::class,
                RerunPipelineCommand::class,
                RetagCommand::class,
                ReembedCommand::class,
            ]);
        }
    }
}
