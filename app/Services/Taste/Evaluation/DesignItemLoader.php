<?php

declare(strict_types=1);

namespace App\Services\Taste\Evaluation;

use App\Enums\Taste\EmbeddingKind;
use App\Models\Taste\Design;
use App\Models\Taste\DesignAttribute;
use App\Models\Taste\DesignEmbedding;
use Illuminate\Support\Facades\Cache;
use TasteLab\PreferenceEngine\Config\Settings;
use TasteLab\PreferenceEngine\Feature\FeatureSpace;
use TasteLab\PreferenceEngine\Feature\FeatureVector;
use TasteLab\PreferenceEngine\Support\Math;

/**
 * Loads published Designs as engine Items.
 *
 * Performance contract (review Medium): never hydrate every unseen
 * design/tag/vector under the session lock. Candidate loading first
 * selects a deterministic ID shortlist (candidate-pool size) with a
 * single light query, then hydrates only that shortlist — and only the
 * designs whose compact versioned feature vector is not already cached.
 * The cache key incorporates the feature-space hash, capture, taxonomy
 * version and an attributes/embeddings fingerprint (count + latest
 * update), so a retag produces a new key instead of a stale vector.
 */
final class DesignItemLoader
{
    private const string CACHE_PREFIX = 'taste:design-vector:v1:';

    /**
     * Load published designs not in $excludedIds as DesignItem instances,
     * shortlisted to the configured candidate-pool size before hydration.
     *
     * @param  list<string>  $excludedIds
     * @return list<DesignItem>
     */
    public function loadPublishedCandidates(
        FeatureSpace $space,
        Settings $settings,
        int $taxonomyVersion,
        array $excludedIds = [],
    ): array {
        $ids = $this->shortlistIds($space, $settings, $excludedIds);

        if ($ids === []) {
            return [];
        }

        return array_values($this->loadByIds($ids, $space, $settings, $taxonomyVersion));
    }

    /**
     * Deterministic ID-only shortlist. The pool is re-drawn as seen ids
     * grow, so unseen designs rotate into the shortlist over rounds.
     *
     * @param  list<string>  $excludedIds
     * @return list<string>
     */
    private function shortlistIds(FeatureSpace $space, Settings $settings, array $excludedIds): array
    {
        $limit = $settings->candidatePoolNearest + $settings->candidatePoolRandom;

        $query = Design::query()
            ->published()
            ->select(['id'])
            ->orderBy('id');

        if ($excludedIds !== []) {
            $query->whereNotIn('id', $excludedIds);
        }

        /** @var list<string> $ids */
        $ids = $query->pluck('id')->map(static fn (mixed $id): string => (string) $id)->all();

        if ($limit <= 0 || count($ids) <= $limit) {
            return $ids;
        }

        $seed = sha1($space->hash().'|'.implode(',', $excludedIds).'|'.$limit);
        $rng = Math::deterministicRandomizer($seed);
        $shuffled = $rng->shuffleArray($ids);

        $shortlist = array_slice($shuffled, 0, $limit);
        sort($shortlist);

        return $shortlist;
    }

    /**
     * Load specific designs by ID keyed by design ID. Designs with a
     * fresh cached compact vector are served without hydrating their
     * attribute/embedding relations.
     *
     * @param  list<string>  $ids
     * @return array<string, DesignItem>
     */
    public function loadByIds(
        array $ids,
        FeatureSpace $space,
        Settings $settings,
        int $taxonomyVersion,
    ): array {
        if ($ids === []) {
            return [];
        }

        $embeddingModel = (string) config('taste.embeddings.model', 'google/gemini-embedding-2');
        $fingerprints = $this->fingerprints($ids, $taxonomyVersion, $embeddingModel);

        $items = [];
        $missIds = [];

        foreach ($ids as $id) {
            $cached = $this->cachedItem($id, $space, $taxonomyVersion, $fingerprints[$id] ?? null);
            if ($cached !== null) {
                $items[$id] = $cached;
            } else {
                $missIds[] = $id;
            }
        }

        if ($missIds !== []) {
            $designs = Design::query()
                ->whereIn('id', $missIds)
                ->select(['id', 'current_capture_id', 'quality', 'status', 'updated_at'])
                ->with([
                    'currentCapture:id,measured',
                    'attributes' => static function ($q) use ($taxonomyVersion): void {
                        $q->forVersion($taxonomyVersion)
                            ->select(['id', 'design_id', 'capture_id', 'attribute_key', 'taxonomy_version', 'source', 'distribution', 'value']);
                    },
                    'embeddings' => static function ($q) use ($embeddingModel): void {
                        $q->kind(EmbeddingKind::Image)
                            ->forModel($embeddingModel)
                            ->select(['id', 'design_id', 'capture_id', 'kind', 'model', 'dims', 'vector']);
                    },
                ])
                ->get();

            foreach ($designs as $design) {
                $item = new DesignItem($design, $space, $settings, $taxonomyVersion, $embeddingModel);
                $items[$design->id] = $item;
                $this->storeCachedVector($item, $space, $taxonomyVersion, $fingerprints[$design->id] ?? $this->fingerprintFor($design->id, $taxonomyVersion, $embeddingModel));
            }
        }

        $ordered = [];
        foreach ($ids as $id) {
            if (isset($items[$id])) {
                $ordered[$id] = $items[$id];
            }
        }

        return $ordered;
    }

    public function loadOne(
        Design $design,
        FeatureSpace $space,
        Settings $settings,
        int $taxonomyVersion,
    ): DesignItem {
        $embeddingModel = (string) config('taste.embeddings.model', 'google/gemini-embedding-2');

        $design->loadMissing([
            'currentCapture:id,measured',
            'attributes' => static function ($q) use ($taxonomyVersion): void {
                $q->forVersion($taxonomyVersion)
                    ->select(['id', 'design_id', 'capture_id', 'attribute_key', 'taxonomy_version', 'source', 'distribution', 'value']);
            },
            'embeddings' => static function ($q) use ($embeddingModel): void {
                $q->kind(EmbeddingKind::Image)
                    ->forModel($embeddingModel)
                    ->select(['id', 'design_id', 'capture_id', 'kind', 'model', 'dims', 'vector']);
            },
        ]);

        return new DesignItem($design, $space, $settings, $taxonomyVersion, $embeddingModel);
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, string>
     */
    private function fingerprints(array $ids, int $taxonomyVersion, string $embeddingModel): array
    {
        $attrRows = DesignAttribute::query()
            ->whereIn('design_id', $ids)
            ->where('taxonomy_version', $taxonomyVersion)
            ->selectRaw('design_id, COUNT(*) as cnt, MAX(updated_at) as latest')
            ->groupBy('design_id')
            ->get();

        $embRows = DesignEmbedding::query()
            ->whereIn('design_id', $ids)
            ->where('kind', EmbeddingKind::Image->value)
            ->where('model', $embeddingModel)
            ->selectRaw('design_id, COUNT(*) as cnt, MAX(updated_at) as latest')
            ->groupBy('design_id')
            ->get();

        $attrById = [];
        foreach ($attrRows as $row) {
            $attrById[(string) $row->getAttribute('design_id')] = ((int) $row->getAttribute('cnt')).'@'.((string) ($row->getAttribute('latest') ?? ''));
        }

        $embById = [];
        foreach ($embRows as $row) {
            $embById[(string) $row->getAttribute('design_id')] = ((int) $row->getAttribute('cnt')).'@'.((string) ($row->getAttribute('latest') ?? ''));
        }

        $fingerprints = [];
        foreach ($ids as $id) {
            $fingerprints[$id] = ($attrById[$id] ?? '0@').'|'.($embById[$id] ?? '0@');
        }

        return $fingerprints;
    }

    private function fingerprintFor(string $designId, int $taxonomyVersion, string $embeddingModel): string
    {
        return $this->fingerprints([$designId], $taxonomyVersion, $embeddingModel)[$designId] ?? '0@|0@';
    }

    private function cacheKey(string $designId, FeatureSpace $space, int $taxonomyVersion, string $fingerprint, ?string $captureId): string
    {
        return self::CACHE_PREFIX.sha1($space->hash().'|'.$taxonomyVersion.'|'.$designId.'|'.($captureId ?? '').'|'.$fingerprint);
    }

    private function cachedItem(string $designId, FeatureSpace $space, int $taxonomyVersion, ?string $fingerprint): ?DesignItem
    {
        if ($fingerprint === null) {
            return null;
        }

        // The capture id is part of the key; read the light design row
        // only (no relations) to build it.
        $row = Design::query()
            ->whereKey($designId)
            ->first(['id', 'current_capture_id', 'quality']);

        if ($row === null) {
            return null;
        }

        /** @var array<string, mixed>|null $payload */
        $payload = Cache::get($this->cacheKey($designId, $space, $taxonomyVersion, $fingerprint, $row->current_capture_id));

        if ($payload === null) {
            return null;
        }

        $vector = isset($payload['values']) && is_array($payload['values'])
            ? FeatureVector::fromNamed($space, is_array($payload['named'] ?? null) ? $payload['named'] : [])
            : null;

        if ($vector === null) {
            return null;
        }

        $design = new Design;
        $design->forceFill([
            'id' => $row->id,
            'current_capture_id' => $row->current_capture_id,
            'quality' => $row->quality,
            'status' => $row->status,
        ]);

        $embedding = isset($payload['embedding']) && is_array($payload['embedding'])
            ? array_values(array_map(static fn (mixed $v): float => (float) $v, $payload['embedding']))
            : null;

        return new DesignItem(
            $design,
            $space,
            new Settings,
            $taxonomyVersion,
            precomputedFeatures: $vector,
            precomputedEmbedding: $embedding,
            precomputedQuality: isset($payload['quality']) && is_numeric($payload['quality']) ? (float) $payload['quality'] : null,
        );
    }

    private function storeCachedVector(DesignItem $item, FeatureSpace $space, int $taxonomyVersion, string $fingerprint): void
    {
        $design = $item->design();

        Cache::forever($this->cacheKey($design->id, $space, $taxonomyVersion, $fingerprint, $design->current_capture_id), [
            'named' => $item->features()->toNamedArray(),
            'values' => $item->features()->values(),
            'embedding' => $item->embedding(),
            'quality' => $item->qualityScore(),
        ]);
    }
}
