<?php

declare(strict_types=1);

namespace TasteLab\Library\Services;

use App\Enums\Taste\AttributeSource;
use App\Enums\Taste\DesignStatus;
use App\Enums\Taste\EmbeddingKind;
use App\Models\Taste\DesignEmbedding;
use App\Support\Taste\EmbeddingVector;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Computes and caches a 2-D PCA projection of published library image embeddings
 * coloured by effective `visual_style` for the coverage dashboard (SPEC §6.8).
 */
final class CoveragePcaService
{
    private const string CACHE_KEY_PREFIX = 'taste:library:coverage_pca:';

    private const int POWER_ITERATIONS = 28;

    public function resolveActiveModel(): string
    {
        $configured = (string) config('taste.embeddings.model', 'google/gemini-embedding-2');

        $hasConfigured = DesignEmbedding::query()
            ->where('kind', EmbeddingKind::Image->value)
            ->where('model', $configured)
            ->exists();

        if ($hasConfigured) {
            return $configured;
        }

        /** @var string|null $fallback */
        $fallback = DesignEmbedding::query()
            ->where('kind', EmbeddingKind::Image->value)
            ->select('model')
            ->groupBy('model')
            ->orderByRaw('COUNT(*) DESC')
            ->value('model');

        return $fallback ?? $configured;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getCached(?string $model = null): ?array
    {
        $targetModel = $model ?? $this->resolveActiveModel();
        $value = Cache::get($this->cacheKey($targetModel));

        if (! is_array($value)) {
            return null;
        }

        /** @var array<string, mixed> $value */
        return $value;
    }

    /**
     * @return array{
     *     model: string,
     *     computed_at: string,
     *     count: int,
     *     dims: int,
     *     explained_variance: list<float>,
     *     points: list<array{
     *         id: string,
     *         site_name: string,
     *         url: string,
     *         visual_style: string,
     *         x: float,
     *         y: float
     *     }>
     * }
     */
    public function computeAndCache(?string $model = null, ?int $taxonomyVersion = null): array
    {
        $targetModel = $model ?? $this->resolveActiveModel();
        $version = $taxonomyVersion ?? app(TaxonomyQueryService::class)->currentVersion();

        $rows = DB::table('taste_design_embeddings as emb')
            ->join('taste_designs as d', 'd.id', '=', 'emb.design_id')
            ->whereNull('d.deleted_at')
            ->where('d.status', DesignStatus::Published->value)
            ->where('emb.kind', EmbeddingKind::Image->value)
            ->where('emb.model', $targetModel)
            ->orderBy('d.id')
            ->select([
                'd.id',
                'd.site_name',
                'd.url',
                'emb.dims',
                'emb.vector',
            ])
            ->get();

        $styleRows = DB::table('taste_design_attributes')
            ->where('attribute_key', 'visual_style')
            ->where('taxonomy_version', $version)
            ->whereIn('source', [AttributeSource::Manual->value, AttributeSource::Ai->value])
            ->whereIn('design_id', $rows->pluck('id')->all())
            ->get(['design_id', 'source', 'value']);

        $styleByDesign = [];
        foreach ($styleRows as $styleRow) {
            $designId = (string) $styleRow->design_id;
            $source = (string) $styleRow->source;
            if ($source === AttributeSource::Manual->value || ! isset($styleByDesign[$designId])) {
                $styleByDesign[$designId] = $styleRow->value !== null ? (string) $styleRow->value : 'untagged';
            }
        }

        $items = [];
        $dims = 0;

        foreach ($rows as $row) {
            if (! is_string($row->vector) || $row->vector === '') {
                continue;
            }

            $rowDims = (int) $row->dims;
            if ($dims === 0) {
                $dims = $rowDims;
            }

            if ($rowDims !== $dims || $dims <= 0) {
                continue;
            }

            $vec = EmbeddingVector::fromBinary($row->vector, $rowDims)->toArray();
            $designId = (string) $row->id;

            $items[] = [
                'id' => $designId,
                'site_name' => $row->site_name !== null && $row->site_name !== '' ? (string) $row->site_name : (string) $row->url,
                'url' => (string) $row->url,
                'visual_style' => $styleByDesign[$designId] ?? 'untagged',
                'vec' => $vec,
            ];
        }

        $count = count($items);
        $points = [];
        $explainedVariance = [0.0, 0.0];

        if ($count === 1) {
            $points[] = [
                'id' => $items[0]['id'],
                'site_name' => $items[0]['site_name'],
                'url' => $items[0]['url'],
                'visual_style' => $items[0]['visual_style'],
                'x' => 0.0,
                'y' => 0.0,
            ];
        } elseif ($count >= 2 && $dims >= 1) {
            [$coords, $explainedVariance] = $this->projectTopTwoComponents(
                array_map(static fn (array $item): array => $item['vec'], $items),
                $dims,
            );

            foreach ($items as $idx => $item) {
                $points[] = [
                    'id' => $item['id'],
                    'site_name' => $item['site_name'],
                    'url' => $item['url'],
                    'visual_style' => $item['visual_style'],
                    'x' => round($coords[$idx][0], 5),
                    'y' => round($coords[$idx][1], 5),
                ];
            }
        }

        $payload = [
            'model' => $targetModel,
            'computed_at' => now()->toIso8601String(),
            'count' => $count,
            'dims' => $dims,
            'explained_variance' => $explainedVariance,
            'points' => $points,
        ];

        $ttlSeconds = max(60, (int) config('taste.curation.pca_projection_cache_ttl_seconds', 86400));
        Cache::put($this->cacheKey($targetModel), $payload, now()->addSeconds($ttlSeconds));

        return $payload;
    }

    public function invalidate(?string $model = null): void
    {
        if ($model !== null && $model !== '') {
            Cache::forget($this->cacheKey($model));

            return;
        }

        $models = array_unique(array_filter([
            (string) config('taste.embeddings.model'),
            ...DesignEmbedding::query()->distinct()->pluck('model')->all(),
        ]));

        foreach ($models as $knownModel) {
            Cache::forget($this->cacheKey((string) $knownModel));
        }
    }

    /**
     * Covariance-free deterministic power iteration for top-2 principal components.
     *
     * @param  list<list<float>>  $vectors
     * @return array{0: list<array{0: float, 1: float}>, 1: list<float>}
     */
    private function projectTopTwoComponents(array $vectors, int $dims): array
    {
        $n = count($vectors);

        // Compute mean vector.
        $mean = $this->zeroVector($dims);
        foreach ($vectors as $vec) {
            for ($d = 0; $d < $dims; $d++) {
                $mean[$d] += $vec[$d];
            }
        }
        for ($d = 0; $d < $dims; $d++) {
            $mean[$d] /= $n;
        }

        // Center matrix X and track total variance.
        $centered = [];
        $totalEnergy = 0.0;
        foreach ($vectors as $vec) {
            $row = [];
            for ($d = 0; $d < $dims; $d++) {
                $val = $vec[$d] - $mean[$d];
                $row[] = $val;
                $totalEnergy += $val * $val;
            }
            $centered[] = $row;
        }

        if ($totalEnergy <= 1e-12) {
            $zeros = [];
            for ($i = 0; $i < $n; $i++) {
                $zeros[] = [0.0, 0.0];
            }

            return [$zeros, [0.0, 0.0]];
        }

        [$pc1, $lambda1] = $this->powerIterate($centered, $dims, []);
        $pc2 = $this->zeroVector($dims);
        $lambda2 = 0.0;

        if ($dims >= 2) {
            [$pc2, $lambda2] = $this->powerIterate($centered, $dims, [$pc1]);
        }

        $coords = [];
        foreach ($centered as $row) {
            $x = $this->dot($row, $pc1);
            $y = $dims >= 2 ? $this->dot($row, $pc2) : 0.0;
            $coords[] = [$x, $y];
        }

        $ev1 = round(min(1.0, max(0.0, $lambda1 / $totalEnergy)), 4);
        $ev2 = round(min(1.0, max(0.0, $lambda2 / $totalEnergy)), 4);

        return [$coords, [$ev1, $ev2]];
    }

    /**
     * @param  list<list<float>>  $centered
     * @param  list<list<float>>  $orthogonalTo
     * @return array{0: list<float>, 1: float}
     */
    private function powerIterate(array $centered, int $dims, array $orthogonalTo): array
    {
        $n = count($centered);
        $v = [];
        $phase = count($orthogonalTo) + 1;
        for ($d = 0; $d < $dims; $d++) {
            $v[] = sin(($d + 1) * $phase * 0.6180339887) + 1.0 / ($d + $phase + 1);
        }

        $v = $this->orthogonalizeAndNormalize($v, $orthogonalTo);
        if ($v === null) {
            return [$this->zeroVector($dims), 0.0];
        }

        $eigenvalue = 0.0;

        for ($iter = 0; $iter < self::POWER_ITERATIONS; $iter++) {
            $u = [];
            for ($i = 0; $i < $n; $i++) {
                $u[] = $this->dot($centered[$i], $v);
            }

            $w = $this->zeroVector($dims);
            for ($i = 0; $i < $n; $i++) {
                $ui = $u[$i];
                if ($ui === 0.0) {
                    continue;
                }
                $row = $centered[$i];
                for ($d = 0; $d < $dims; $d++) {
                    $w[$d] += $ui * $row[$d];
                }
            }

            $next = $this->orthogonalizeAndNormalize(array_values($w), $orthogonalTo);
            if ($next === null) {
                return [$v, 0.0];
            }

            $eigenvalue = $this->norm(array_values($w));
            $diff = 0.0;
            for ($d = 0; $d < $dims; $d++) {
                $delta = $next[$d] - $v[$d];
                $diff += $delta * $delta;
            }

            $v = $next;
            if ($diff < 1e-10) {
                break;
            }
        }

        // Compute exact Rayleigh quotient ||X v||^2.
        $energy = 0.0;
        foreach ($centered as $row) {
            $proj = $this->dot($row, $v);
            $energy += $proj * $proj;
        }

        return [$v, max($energy, $eigenvalue * 0.0)];
    }

    /**
     * @param  list<float>  $v
     * @param  list<list<float>>  $basis
     * @return list<float>|null
     */
    private function orthogonalizeAndNormalize(array $v, array $basis): ?array
    {
        $dims = count($v);
        $current = $v;

        foreach ($basis as $b) {
            $proj = $this->dot($current, $b);
            $updated = [];
            for ($d = 0; $d < $dims; $d++) {
                $updated[] = $current[$d] - $proj * $b[$d];
            }
            $current = $updated;
        }

        $norm = $this->norm($current);
        if ($norm <= 1e-12) {
            return null;
        }

        $normalized = [];
        for ($d = 0; $d < $dims; $d++) {
            $normalized[] = $current[$d] / $norm;
        }

        return $normalized;
    }

    /**
     * @return list<float>
     */
    private function zeroVector(int $dims): array
    {
        $vec = [];
        for ($d = 0; $d < $dims; $d++) {
            $vec[] = 0.0;
        }

        return $vec;
    }

    /**
     * @param  list<float>  $a
     * @param  list<float>  $b
     */
    private function dot(array $a, array $b): float
    {
        $sum = 0.0;
        $len = count($a);
        for ($i = 0; $i < $len; $i++) {
            $sum += $a[$i] * $b[$i];
        }

        return $sum;
    }

    /**
     * @param  list<float>  $v
     */
    private function norm(array $v): float
    {
        $sum = 0.0;
        foreach ($v as $val) {
            $sum += $val * $val;
        }

        return sqrt($sum);
    }

    private function cacheKey(string $model): string
    {
        return self::CACHE_KEY_PREFIX.sha1($model);
    }
}
