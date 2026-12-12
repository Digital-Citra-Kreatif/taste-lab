<?php

declare(strict_types=1);

namespace TasteLab\Ai\Config;

use Illuminate\Database\QueryException;
use Sunrice\Admin\Resources\Forms\ListInput;
use TasteLab\Settings\TasteSettings;

/**
 * Syncs DB-backed TasteSettings overrides onto runtime config('taste.*') and config('decisions.*').
 * Unset (null) DB fields preserve config/taste.php and .env defaults.
 */
final class TasteAiConfig
{
    /** @var array<string, mixed>|null */
    private ?array $baseTaste = null;

    /** @return array<string, mixed> */
    public function captureBase(): array
    {
        if ($this->baseTaste === null) {
            $this->baseTaste = [
                'tiers' => config('taste.tiers'),
                'decisions' => config('taste.decisions'),
                'embeddings' => config('taste.embeddings'),
                'ai' => config('taste.ai'),
                'budgets' => config('taste.budgets'),
            ];
        }

        return $this->baseTaste;
    }

    public function sync(bool $restoreBaseFirst = false): void
    {
        $base = $this->captureBase();

        if ($restoreBaseFirst) {
            config([
                'taste.tiers' => $base['tiers'],
                'taste.decisions' => $base['decisions'],
                'taste.embeddings' => $base['embeddings'],
                'taste.ai' => $base['ai'],
                'taste.budgets' => $base['budgets'],
            ]);
        }

        try {
            $settings = new TasteSettings;
        } catch (QueryException) {
            $this->syncDecisionsPackage();

            return;
        }

        // Ember-only mode (TASTE_AI_PROFILE=ember): DB tier/decisions/
        // embeddings values must not silently reintroduce OpenRouter. Force
        // every tier onto Meta Ember and ignore those DB fields until the
        // env flag is unset; budgets/timeouts/logging below still sync.
        if (AiProfile::isEmberOnly()) {
            config(['taste.tiers' => AiProfile::applyEmberTiers((array) config('taste.tiers', []))]);
            config([
                'taste.decisions.ember_only' => true,
                'taste.embeddings.enabled' => false,
            ]);
        } else {
            foreach (['cheap', 'profile', 'create', 'image'] as $tier) {
                $providerProp = "{$tier}_provider";
                $modelProp = "{$tier}_model";
                $fallbacksProp = "{$tier}_fallbacks";

                if ($settings->{$providerProp} !== null) {
                    config(["taste.tiers.{$tier}.provider" => $settings->{$providerProp}]);
                }
                if ($settings->{$modelProp} !== null) {
                    config(["taste.tiers.{$tier}.model" => $settings->{$modelProp}]);
                }
                if ($settings->{$fallbacksProp} !== null) {
                    config(["taste.tiers.{$tier}.fallbacks" => TasteSettings::parseTierFallbacks($settings->{$fallbacksProp})]);
                }
            }

            if ($settings->decisions_model !== null) {
                config(['taste.decisions.model' => $settings->decisions_model]);
            }
            if ($settings->decisions_fallbacks !== null) {
                config(['taste.decisions.fallbacks' => ListInput::items($settings->decisions_fallbacks)]);
            }

            if ($settings->embeddings_model !== null) {
                config(['taste.embeddings.model' => $settings->embeddings_model]);
            }
        }

        config(['taste.decisions.ember_only' => AiProfile::isEmberOnly()]);
        config(['taste.embeddings.enabled' => ! AiProfile::isEmberOnly()]);

        if ($settings->decisions_timeout_seconds !== null) {
            config(['taste.decisions.timeout_seconds' => $settings->decisions_timeout_seconds]);
        }

        if ($settings->ai_timeout_seconds !== null) {
            config(['taste.ai.timeout_seconds' => $settings->ai_timeout_seconds]);
        }
        if ($settings->ai_store_prompts !== null) {
            config(['taste.ai.store_prompts' => $settings->ai_store_prompts]);
        }
        if ($settings->ai_prompt_retention_days !== null) {
            config(['taste.ai.prompt_retention_days' => $settings->ai_prompt_retention_days]);
        }

        if ($settings->budget_curation_monthly_usd !== null) {
            config(['taste.budgets.curation_monthly_usd' => $settings->budget_curation_monthly_usd]);
        }
        if ($settings->budget_project_create_usd !== null) {
            config(['taste.budgets.project_create_usd' => $settings->budget_project_create_usd]);
        }
        if ($settings->budget_global_daily_usd !== null) {
            config(['taste.budgets.global_daily_usd' => $settings->budget_global_daily_usd]);
        }

        $this->syncDecisionsPackage();
    }

    public function syncDecisionsPackage(): void
    {
        $openRouterKey = config('taste.providers.openrouter.key');
        if (is_string($openRouterKey) && $openRouterKey !== '') {
            config(['decisions.api_key' => $openRouterKey]);
        }

        $decisions = (array) config('taste.decisions', []);
        if (is_string($decisions['model'] ?? null) && $decisions['model'] !== '') {
            config(['decisions.model' => $decisions['model']]);
        }
        if (is_array($decisions['fallbacks'] ?? null)) {
            config(['decisions.fallbacks' => array_values(array_map('strval', $decisions['fallbacks']))]);
        }
        if (isset($decisions['timeout_seconds']) && is_numeric($decisions['timeout_seconds'])) {
            config(['decisions.timeout' => (int) $decisions['timeout_seconds']]);
        }

        // SPEC §11.5: Decisions results are cached forever by hash(model, questions, state)
        // unless disabled via DECISIONS_CACHE_ENABLED=false.
        config([
            'decisions.cache.enabled' => (bool) config('taste.decisions.cache_enabled', true),
            'decisions.cache.ttl' => config('taste.decisions.cache_ttl'),
        ]);
    }
}
