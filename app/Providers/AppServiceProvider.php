<?php

declare(strict_types=1);

namespace App\Providers;

use App\Models\Taste\Design;
use App\Models\Taste\DesignEmbedding;
use App\Models\Taste\Project;
use App\Policies\Taste\ProjectPolicy;
use App\Services\Taste\Contracts\SessionInitializer;
use App\Services\Taste\NullSessionInitializer;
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
        $this->app->singletonIf(CurationActions::class, NullCurationActions::class);
        $this->app->singleton(EmbeddingMatrixService::class);
        $this->app->bind(SessionInitializer::class, NullSessionInitializer::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gate::policy(Project::class, ProjectPolicy::class);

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
