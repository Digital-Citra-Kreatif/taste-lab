<?php

declare(strict_types=1);

namespace TasteLab\Ai;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use RuntimeException;
use Sunrice\Admin\Events\SettingsSaved;
use TasteLab\Ai\Budgets\BudgetGuard;
use TasteLab\Ai\Config\TasteAiConfig;
use TasteLab\Ai\Console\PruneAiPromptsCommand;
use TasteLab\Ai\Decisions\DecisionsRunner;
use TasteLab\Ai\Embeddings\EmbeddingsClient;
use TasteLab\Ai\Fake\FakeDecisionsRunner;
use TasteLab\Ai\Fake\FakeEmbeddingsClient;
use TasteLab\Ai\Fake\FakeTierClient;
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

        // Offline demo mode (TASTE_FAKE_AI=true): bind deterministic fake
        // implementations instead of the real paid clients. The closures
        // read config at resolution time so tests can flip the flag
        // before first use. Fake mode is refused in production (boot()).
        $this->app->singleton(TierClient::class, static function ($app): TierClient {
            if ((bool) config('taste.fake_ai', false)) {
                /** @var AiCallLogger $logger */
                $logger = $app->make(AiCallLogger::class);

                return new FakeTierClient($logger);
            }

            /** @var ModelChain $chain */
            $chain = $app->make(ModelChain::class);
            /** @var AiCallLogger $logger */
            $logger = $app->make(AiCallLogger::class);
            /** @var BudgetGuard $budgets */
            $budgets = $app->make(BudgetGuard::class);

            return new TierClient($chain, $logger, $budgets);
        });

        $this->app->singleton(DecisionsRunner::class, static function ($app): DecisionsRunner {
            if ((bool) config('taste.fake_ai', false)) {
                /** @var AiCallLogger $logger */
                $logger = $app->make(AiCallLogger::class);

                return new FakeDecisionsRunner($logger);
            }

            /** @var TierClient $tiers */
            $tiers = $app->make(TierClient::class);
            /** @var BudgetGuard $budgets */
            $budgets = $app->make(BudgetGuard::class);

            return new DecisionsRunner($tiers, $budgets);
        });

        $this->app->singleton(EmbeddingsClient::class, static function ($app): EmbeddingsClient {
            if ((bool) config('taste.fake_ai', false)) {
                /** @var AiCallLogger $logger */
                $logger = $app->make(AiCallLogger::class);

                return new FakeEmbeddingsClient($logger);
            }

            /** @var AiCallLogger $logger */
            $logger = $app->make(AiCallLogger::class);
            /** @var BudgetGuard $budgets */
            $budgets = $app->make(BudgetGuard::class);

            return new EmbeddingsClient($logger, $budgets);
        });
    }

    public function boot(): void
    {
        if ((bool) config('taste.fake_ai', false) && $this->app->environment('production')) {
            throw new RuntimeException(
                'TASTE_FAKE_AI is enabled in production. Fake AI must never run in production; unset TASTE_FAKE_AI or set it to false.',
            );
        }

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
