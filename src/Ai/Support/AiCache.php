<?php

declare(strict_types=1);

namespace TasteLab\Ai\Support;

use Closure;
use Illuminate\Support\Facades\Cache;

/**
 * Cache key builders and helpers for SPEC §11.5:
 * - Decisions caching is handled inside laravel-decisions by hash(model, questions, state).
 * - Tagging calls include taxonomy_version in state/key.
 * - Descriptions and embeddings are keyed by capture id + model.
 */
final class AiCache
{
    public static function descriptionKey(string $captureId, string $model): string
    {
        return 'taste:ai:description:'.$captureId.':'.sha1($model);
    }

    public static function embeddingKey(string $captureId, string $kind, string $model): string
    {
        return 'taste:ai:embedding:'.$kind.':'.$captureId.':'.sha1($model);
    }

    public static function tagKey(string $captureId, int|string $taxonomyVersion, string $model): string
    {
        return 'taste:ai:tag:'.$captureId.':v'.$taxonomyVersion.':'.sha1($model);
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function rememberDescription(string $captureId, string $model, Closure $callback, ?string $store = null): mixed
    {
        return Cache::store($store)->rememberForever(
            self::descriptionKey($captureId, $model),
            $callback,
        );
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function rememberEmbedding(string $captureId, string $kind, string $model, Closure $callback, ?string $store = null): mixed
    {
        return Cache::store($store)->rememberForever(
            self::embeddingKey($captureId, $kind, $model),
            $callback,
        );
    }
}
