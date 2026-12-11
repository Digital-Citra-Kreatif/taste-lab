<?php

declare(strict_types=1);

namespace TasteLab\Ai\Tiers;

use Laravel\Ai\Ai;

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
