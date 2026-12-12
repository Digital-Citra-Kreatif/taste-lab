<?php

declare(strict_types=1);

namespace TasteLab\Ai\Tiers;

use Laravel\Ai\Ai;
use TasteLab\Ai\Config\AiProfile;

/**
 * Resolves configured model tiers (config('taste.tiers')) and registers each
 * chain step as a laravel/ai provider alias, mirroring sunrice-ai-assistant.
 */
final class ModelChain
{
    public const string ALIAS_PREFIX = 'taste-ai-';

    public function usable(string $provider): bool
    {
        $config = config("taste.providers.{$provider}");
        if (! is_array($config)) {
            return false;
        }

        $driver = $this->driverFor($provider, $config);
        if ($driver === 'ollama') {
            return true;
        }

        if ($driver === 'openai-compatible' && blank($config['url'] ?? null)) {
            return false;
        }

        return filled($config['key'] ?? null);
    }

    /**
     * @return list<array{provider: string, model: string}>
     */
    public function chain(string $tier): array
    {
        // Ember-only mode (TASTE_AI_PROFILE=ember): text/vision tiers are a
        // single Meta Ember step with no OpenRouter fallbacks (an unfunded
        // OpenRouter account must never burn time on HTTP 402s), enforced at
        // runtime so DB settings / config overrides cannot reintroduce them.
        // The image tier resolves to nothing: Meta has no image model and
        // generation stays off.
        if (AiProfile::isEmberOnly()) {
            if ($tier === 'image') {
                return [];
            }

            if (! in_array($tier, ['cheap', 'profile', 'create'], true)) {
                return [];
            }

            return $this->usable(AiProfile::EMBER_PROVIDER)
                ? [['provider' => AiProfile::EMBER_PROVIDER, 'model' => AiProfile::EMBER_MODEL]]
                : [];
        }

        $config = config("taste.tiers.{$tier}");
        if (! is_array($config)) {
            return [];
        }

        $primaryProvider = $config['provider'] ?? null;
        $primaryModel = $config['model'] ?? null;
        if (! is_string($primaryProvider) || ! is_string($primaryModel) || $primaryModel === '') {
            return [];
        }

        $steps = [['provider' => $primaryProvider, 'model' => $primaryModel]];
        foreach ((array) ($config['fallbacks'] ?? []) as $fallback) {
            if (is_array($fallback)
                && is_string($fallback['provider'] ?? null)
                && is_string($fallback['model'] ?? null)
                && $fallback['model'] !== '') {
                $steps[] = ['provider' => $fallback['provider'], 'model' => $fallback['model']];
            }
        }

        $seen = [];

        return array_values(array_filter($steps, function (array $step) use (&$seen): bool {
            $key = $step['provider'].':'.$step['model'];
            if (isset($seen[$key]) || ! $this->usable($step['provider'])) {
                return false;
            }

            return $seen[$key] = true;
        }));
    }

    /**
     * Register each chain step with laravel/ai and return step descriptors.
     *
     * @param  list<array{provider: string, model: string}>  $chain
     * @return list<array{alias: string, provider: string, model: string}>
     */
    public function register(array $chain, ?int $timeout = null): array
    {
        $registered = [];

        foreach ($chain as $index => $step) {
            $alias = self::ALIAS_PREFIX.$index;
            $providerConfig = (array) config("taste.providers.{$step['provider']}", []);
            $driver = $this->driverFor($step['provider'], $providerConfig);

            $aiConfig = [
                'name' => $alias,
                'driver' => $driver,
                'key' => $providerConfig['key'] ?? null,
                'url' => $providerConfig['url'] ?? null,
                'timeout' => $timeout ?? (int) config('taste.ai.timeout_seconds', 60),
            ];

            if (is_array($providerConfig['headers'] ?? null)) {
                $aiConfig['headers'] = $providerConfig['headers'];
            }

            config(["ai.providers.{$alias}" => $aiConfig]);
            Ai::forgetInstance($alias);

            $registered[] = [
                'alias' => $alias,
                'provider' => $step['provider'],
                'model' => $step['model'],
            ];
        }

        return $registered;
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function driverFor(string $provider, array $config): string
    {
        if (is_string($config['driver'] ?? null) && $config['driver'] !== '') {
            return $config['driver'];
        }

        return match ($provider) {
            'openrouter' => 'openrouter',
            'meta' => 'openai-compatible',
            default => $provider,
        };
    }
}
