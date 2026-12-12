<?php

declare(strict_types=1);

namespace TasteLab\Ai\Config;

/**
 * AI provider profile switch (TASTE_AI_PROFILE).
 *
 * `multi` (default): tiers/decisions/embeddings use their configured
 * providers (OpenRouter + Meta) with failover chains.
 * `ember`: every chat/vision tier runs on Meta `muse-ember-1.1` only
 * (no OpenRouter fallbacks, so an unfunded OpenRouter account can never
 * burn time on HTTP 402s), Decisions requests route straight to the
 * cheap-tier structured fallback (flagged uncalibrated), and embeddings
 * are deferred (Meta offers no embedding model) until the profile is
 * switched back and `taste:reembed` backfills them.
 */
final class AiProfile
{
    public const string PROFILE_MULTI = 'multi';

    public const string PROFILE_EMBER = 'ember';

    public const string EMBER_PROVIDER = 'meta';

    public const string EMBER_MODEL = 'muse-ember-1.1';

    public static function name(): string
    {
        $value = strtolower(trim((string) config('taste.ai_profile', self::PROFILE_MULTI)));

        return $value !== '' ? $value : self::PROFILE_MULTI;
    }

    public static function isEmberOnly(): bool
    {
        return self::name() === self::PROFILE_EMBER;
    }

    /**
     * Force every text/vision tier onto Meta Ember with no fallbacks.
     * The image tier is pinned the same way (inert): Meta offers no image
     * generation, and ModelChain refuses to resolve it in ember mode.
     *
     * @param  array<string, mixed>  $tiers
     * @return array<string, mixed>
     */
    public static function applyEmberTiers(array $tiers): array
    {
        foreach (['cheap', 'profile', 'create', 'image'] as $tier) {
            $tiers[$tier] = [
                'provider' => self::EMBER_PROVIDER,
                'model' => self::EMBER_MODEL,
                'fallbacks' => [],
            ];
        }

        return $tiers;
    }

    public static function deferredEmbeddingsMessage(): string
    {
        return 'Embeddings are deferred in Ember-only mode (TASTE_AI_PROFILE=ember): Meta has no embedding model. '
            .'Unset TASTE_AI_PROFILE (or set it to multi) and run taste:reembed to backfill.';
    }
}
