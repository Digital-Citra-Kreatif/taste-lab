<?php

declare(strict_types=1);

namespace App\Providers;

use App\Models\Taste\Design;
use App\Models\Taste\DesignAttribute;
use App\Models\Taste\DesignCapture;
use App\Models\Taste\Project;
use App\Models\Taste\TaxonomyAttribute;
use App\Policies\Taste\ProjectPolicy;
use App\Services\Taste\Contracts\SessionInitializer;
use App\Services\Taste\Evaluation\LibraryStatsRepository;
use App\Services\Taste\EvaluationSessionInitializer;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(LibraryStatsRepository::class);
        $this->app->bind(SessionInitializer::class, EvaluationSessionInitializer::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gate::policy(Project::class, ProjectPolicy::class);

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
    }
}
