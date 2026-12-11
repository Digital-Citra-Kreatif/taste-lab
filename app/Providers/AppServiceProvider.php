<?php

namespace App\Providers;

use App\Models\Taste\Design;
use App\Models\Taste\DesignEmbedding;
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
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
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
