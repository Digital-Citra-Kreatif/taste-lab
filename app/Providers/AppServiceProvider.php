<?php

declare(strict_types=1);

namespace App\Providers;

use App\Events\Taste\SessionConcluded;
use App\Listeners\Taste\QueueProfileGeneration;
use App\Models\Taste\Design;
use App\Models\Taste\DesignAttribute;
use App\Models\Taste\DesignCapture;
use App\Models\Taste\DesignEmbedding;
use App\Models\Taste\Project;
use App\Models\Taste\TaxonomyAttribute;
use App\Policies\Taste\ProjectPolicy;
use App\Services\Taste\Contracts\SessionInitializer;
use App\Services\Taste\Contracts\SwipeSessionDriver;
use App\Services\Taste\Create\Contracts\GenerationTagger;
use App\Services\Taste\Create\DecisionsGenerationTagger;
use App\Services\Taste\Create\Rendering\BrowsershotDirectionRenderer;
use App\Services\Taste\Create\Rendering\DirectionRenderer;
use App\Services\Taste\EvaluateSwipeSessionDriver;
use App\Services\Taste\Evaluation\LibraryStatsRepository;
use App\Services\Taste\EvaluationSessionInitializer;
use App\Services\Taste\PilotPreflight;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use TasteLab\Curation\Contracts\CurationActions;
use TasteLab\Curation\NullCurationActions;
use TasteLab\Library\Services\EmbeddingMatrixService;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(LibraryStatsRepository::class);
        $this->app->bind(SessionInitializer::class, EvaluationSessionInitializer::class);
        $this->app->singletonIf(CurationActions::class, NullCurationActions::class);
        $this->app->singleton(EmbeddingMatrixService::class);
        $this->app->bind(DirectionRenderer::class, BrowsershotDirectionRenderer::class);
        $this->app->bind(GenerationTagger::class, DecisionsGenerationTagger::class);

        $this->app->bind(SwipeSessionDriver::class, function ($app): SwipeSessionDriver {
            /** @var class-string<SwipeSessionDriver> $driver */
            $driver = config('taste.selection.driver', EvaluateSwipeSessionDriver::class);

            return $app->make($driver);
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Pilot preflight at boot: with demo mode off (TASTE_FAKE_AI=false),
        // refuse to start when demo-provenance rows or demo accounts exist
        // in this (real pilot) database. Skips demo mode, unmigrated schema
        // and infrastructure console commands (see PilotPreflight).
        $pilotPreflight = $this->app->make(PilotPreflight::class);

        if ($pilotPreflight->shouldEnforceAtBoot()) {
            $pilotPreflight->assertCleanForPilot();
        }

        Gate::policy(Project::class, ProjectPolicy::class);
        Event::listen(SessionConcluded::class, QueueProfileGeneration::class);

        $invalidateLibraryStats = function (): void {
            $this->app->make(LibraryStatsRepository::class)->invalidate();
        };

        Design::saved($invalidateLibraryStats);
        Design::deleted($invalidateLibraryStats);
        Design::restored($invalidateLibraryStats);
        DesignCapture::saved($invalidateLibraryStats);
        DesignCapture::deleted($invalidateLibraryStats);
        DesignAttribute::saved($invalidateLibraryStats);
        DesignAttribute::deleted($invalidateLibraryStats);
        TaxonomyAttribute::saved($invalidateLibraryStats);
        TaxonomyAttribute::deleted($invalidateLibraryStats);
        DesignEmbedding::saved(static function (DesignEmbedding $embedding): void {
            app(EmbeddingMatrixService::class)->invalidate($embedding->model);
        });

        DesignEmbedding::deleted(static function (DesignEmbedding $embedding): void {
            app(EmbeddingMatrixService::class)->invalidate($embedding->model);
        });

        Design::deleted(static function (): void {
            app(EmbeddingMatrixService::class)->invalidate();
        });

        Design::restored(static function (): void {
            app(EmbeddingMatrixService::class)->invalidate();
        });
    }
}
