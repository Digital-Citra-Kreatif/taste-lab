<?php

declare(strict_types=1);

namespace TasteLab\Ai;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Sunrice\Admin\Events\SettingsSaved;
use TasteLab\Ai\Budgets\BudgetGuard;
use TasteLab\Ai\Config\TasteAiConfig;
use TasteLab\Ai\Console\PruneAiPromptsCommand;
use TasteLab\Ai\Decisions\DecisionsRunner;
use TasteLab\Ai\Embeddings\EmbeddingsClient;
use TasteLab\Ai\Listeners\LogDecisionAttempt;
use TasteLab\Ai\Logging\AiCallLogger;
use TasteLab\Ai\Tiers\ModelChain;
use TasteLab\Ai\Tiers\TierClient;
use TasteLab\Decisions\Events\DecisionAttempted;
use TasteLab\Settings\TasteSettings;

final class TasteAiServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(TasteAiConfig::class);
        $this->app->singleton(AiCallLogger::class);
        $this->app->singleton(BudgetGuard::class);
        $this->app->singleton(ModelChain::class);
        $this->app->singleton(TierClient::class);
        $this->app->singleton(DecisionsRunner::class);
        $this->app->singleton(EmbeddingsClient::class);
    }

    public function boot(): void
    {
        $this->app->make(TasteAiConfig::class)->sync();

        Event::listen(DecisionAttempted::class, LogDecisionAttempt::class);

        Event::listen(SettingsSaved::class, function (SettingsSaved $event): void {
            if ($event->section === TasteSettings::key()) {
                $this->app->make(TasteAiConfig::class)->sync(restoreBaseFirst: true);
            }
        });

        if ($this->app->runningInConsole()) {
            $this->commands([
                PruneAiPromptsCommand::class,
            ]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('taste:ai:prune-prompts')->daily()->withoutOverlapping();
        });
    }
}
