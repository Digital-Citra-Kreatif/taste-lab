<?php

declare(strict_types=1);

namespace App\Services\Taste\Evaluation;

use App\Enums\Taste\AttributeKind;
use App\Enums\Taste\AttributeSource;
use App\Enums\Taste\EmbeddingKind;
use App\Models\Taste\Design;
use App\Models\Taste\DesignAttribute;
use App\Models\Taste\DesignEmbedding;
use App\Models\Taste\TaxonomyAttribute;
use Illuminate\Support\Facades\Cache;
use TasteLab\PreferenceEngine\Config\Settings;
use TasteLab\PreferenceEngine\Contracts\Item;
use TasteLab\PreferenceEngine\Feature\FeatureVector;
use TasteLab\PreferenceEngine\Selection\Clusterer;
use TasteLab\PreferenceEngine\Support\Math;

/**
 * Caches library-level statistics (measured attribute means/stds and explore embedding clusters)
 * and invalidates automatically when designs, attributes, captures, or taxonomy change.
 */
final class LibraryStatsRepository
{
    public const string VERSION_CACHE_KEY = 'taste:evaluate:library_version';

    public function cacheVersion(): int
    {
        Cache::add(self::VERSION_CACHE_KEY, 1);

        return (int) Cache::get(self::VERSION_CACHE_KEY, 1);
    }

    public function invalidate(): void
    {
        if (! Cache::add(self::VERSION_CACHE_KEY, 2)) {
            Cache::increment(self::VERSION_CACHE_KEY);
        }
    }

    /**
     * Compute or retrieve cached mean/std for each measured attribute across published designs.
     *
     * @return array<string, array{mean: float, std: float}>
     */
    public function measuredStats(int $taxonomyVersion): array
    {
        $libVersion = $this->cacheVersion();
        $cacheKey = "taste:evaluate:library_stats:v{$taxonomyVersion}:g{$libVersion}";

        /** @var array<string, array{mean: float, std: float}> $stats */
        $stats = Cache::rememberForever($cacheKey, function () use ($taxonomyVersion): array {
            /** @var list<string> $measuredKeys */
            $measuredKeys = TaxonomyAttribute::query()
                ->forVersion($taxonomyVersion)
                ->where('kind', AttributeKind::Measured->value)
                ->pluck('key')
                ->all();

            if ($measuredKeys === []) {
                return [];
            }

            $designs = Design::query()
                ->published()
                ->select(['id', 'current_capture_id'])
                ->with([
                    'currentCapture:id,measured',
                    'attributes' => static function ($query) use ($taxonomyVersion, $measuredKeys): void {
                        $query->forVersion($taxonomyVersion)
                            ->whereIn('attribute_key', $measuredKeys)
                            ->select(['id', 'design_id', 'capture_id', 'attribute_key', 'source', 'value']);
                    },
                ])
                ->get();

            /** @var array<string, list<float>> $valuesByKey */
            $valuesByKey = [];
            foreach ($measuredKeys as $key) {
                $valuesByKey[$key] = [];
            }

            foreach ($designs as $design) {
                $byKey = $this->indexMeasuredAttributes($design);
                $captureMeasured = $design->currentCapture !== null ? ($design->currentCapture->measured ?? []) : [];

                foreach ($measuredKeys as $key) {
                    $raw = $this->resolveMeasuredValue($key, $byKey, $captureMeasured);
                    if ($raw !== null) {
                        $valuesByKey[$key][] = $raw;
                    }
                }
            }

            $result = [];
            foreach ($valuesByKey as $key => $values) {
                $count = count($values);
                if ($count === 0) {
                    $result[$key] = ['mean' => 0.0, 'std' => 1.0];

                    continue;
                }

                $mean = array_sum($values) / $count;
                if ($count < 2) {
                    $result[$key] = ['mean' => $mean, 'std' => 1.0];

                    continue;
                }

                $sqDiffSum = 0.0;
                foreach ($values as $value) {
                    $diff = $value - $mean;
                    $sqDiffSum += $diff * $diff;
                }

                $std = sqrt($sqDiffSum / $count);
                if ($std <= 1e-6) {
                    $std = 1.0;
                }

                $result[$key] = ['mean' => $mean, 'std' => $std];
            }

            return $result;
        });

        return $stats;
    }

    /**
     * Compute or retrieve cached k-means cluster assignments over published image embeddings.
     *
     * @return array<string, int>
     */
    public function exploreClusterAssignments(Settings $settings): array
    {
        $libVersion = $this->cacheVersion();
        $embeddingModel = (string) config('taste.embeddings.model', 'google/gemini-embedding-2');
        $cacheKey = sprintf(
            'taste:evaluate:explore_clusters:k%d:i%d:m%s:g%d',
            $settings->exploreClusterCount,
            $settings->exploreClusterMaxIterations,
            sha1($embeddingModel),
            $libVersion,
        );

        /** @var array<string, int> $assignments */
        $assignments = Cache::rememberForever($cacheKey, function () use ($settings, $embeddingModel): array {
            $designs = Design::query()
                ->published()
                ->select(['id', 'current_capture_id'])
                ->with([
                    'embeddings' => static function ($query) use ($embeddingModel): void {
                        $query->kind(EmbeddingKind::Image)
                            ->forModel($embeddingModel)
                            ->select(['id', 'design_id', 'capture_id', 'kind', 'model', 'dims', 'vector']);
                    },
                ])
                ->orderBy('id')
                ->get();

            $items = [];
            $expectedDims = null;

            foreach ($designs as $design) {
                $embedding = $this->pickImageEmbedding($design);
                if ($embedding === null) {
                    continue;
                }

                $vec = $embedding->toVector()->toArray();
                if ($expectedDims === null) {
                    $expectedDims = count($vec);
                } elseif (count($vec) !== $expectedDims) {
                    continue;
                }

                $items[] = new class($design->id, $vec) implements Item
                {
                    /** @param list<float> $vec */
                    public function __construct(
                        private readonly string $itemId,
                        private readonly array $vec,
                    ) {}

                    public function id(): string
                    {
                        return $this->itemId;
                    }

                    public function features(): FeatureVector
                    {
                        return new FeatureVector([1.0], ['_bias'], 'cluster-only');
                    }

                    /** @return list<float>|null */
                    public function embedding(): ?array
                    {
                        return $this->vec === [] ? null : $this->vec;
                    }
                };
            }

            if ($items === []) {
                return [];
            }

            $clustered = Clusterer::cluster(
                $items,
                $settings->exploreClusterCount,
                Math::deterministicRandomizer('library-explore-clusters'),
                $settings->exploreClusterMaxIterations,
            );

            return $clustered['assignments'];
        });

        return $assignments;
    }

    /**
     * @return array<string, array{manual?: DesignAttribute, measured?: DesignAttribute, ai?: DesignAttribute}>
     */
    private function indexMeasuredAttributes(Design $design): array
    {
        $indexed = [];
        $currentCaptureId = $design->current_capture_id;

        foreach ($design->attributes as $attribute) {
            $key = $attribute->attribute_key;
            $bucket = $attribute->source->value;

            if (! isset($indexed[$key][$bucket])) {
                $indexed[$key][$bucket] = $attribute;

                continue;
            }

            // Prefer rows tied to the current capture over older captures.
            if ($currentCaptureId !== null && $attribute->capture_id === $currentCaptureId) {
                $indexed[$key][$bucket] = $attribute;
            }
        }

        return $indexed;
    }

    /**
     * @param  array<string, array{manual?: DesignAttribute, measured?: DesignAttribute, ai?: DesignAttribute}>  $byKey
     * @param  array<string, mixed>  $captureMeasured
     */
    private function resolveMeasuredValue(string $key, array $byKey, array $captureMeasured): ?float
    {
        foreach ([AttributeSource::Manual->value, AttributeSource::Measured->value, AttributeSource::Ai->value] as $sourceKey) {
            $attr = $byKey[$key][$sourceKey] ?? null;
            if ($attr !== null && $attr->value !== null && is_numeric($attr->value)) {
                return (float) $attr->value;
            }
        }

        $raw = $captureMeasured[$key] ?? null;

        return is_numeric($raw) ? (float) $raw : null;
    }

    private function pickImageEmbedding(Design $design): ?DesignEmbedding
    {
        $currentCaptureId = $design->current_capture_id;
        $fallback = null;

        foreach ($design->embeddings as $embedding) {
            if ($currentCaptureId !== null && $embedding->capture_id === $currentCaptureId) {
                return $embedding;
            }

            $fallback ??= $embedding;
        }

        return $fallback;
    }
}
