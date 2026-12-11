<?php

declare(strict_types=1);

namespace App\Providers;

use App\Models\Taste\Project;
use App\Policies\Taste\ProjectPolicy;
use App\Services\Taste\Contracts\SessionInitializer;
use App\Services\Taste\NullSessionInitializer;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(SessionInitializer::class, NullSessionInitializer::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gate::policy(Project::class, ProjectPolicy::class);
    }
}
