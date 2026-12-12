<?php

declare(strict_types=1);

namespace TasteLab\Library\Services;

use App\Enums\Taste\AttributeKind;
use App\Enums\Taste\DesignStatus;
use App\Enums\Taste\EmbeddingKind;
use App\Models\Taste\Design;
use App\Models\Taste\DesignEmbedding;
use App\Models\Taste\TaxonomyAttribute;
use App\Support\Taste\EmbeddingVector;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Maintains a cached matrix of normalized image embedding vectors per model
 * for fast in-PHP cosine similarity lookups (SPEC §6.6).
 */
final class EmbeddingMatrixService
{
    private const string CACHE_KEY_PREFIX = 'taste:library:embedding_matrix:';

    /**
     * Per-process in-memory cache keyed by embedding model name.
     *
     * @var array<string, array<string, EmbeddingVector>>
     */
    private array $memoryCache = [];

    /**
     * Return normalized image vectors keyed by design ULID for a single model.
     *
     * @return array<string, EmbeddingVector>
     */
    public function matrixForModel(string $model): array
    {
        if (isset($this->memoryCache[$model])) {
            return $this->memoryCache[$model];
        }

        $ttlSeconds = max(60, (int) config('taste.curation.embedding_matrix_cache_ttl_seconds', 3600));

        /** @var array<string, mixed> $cached */
        $cached = Cache::remember(
            $this->cacheKey($model),
            now()->addSeconds($ttlSeconds),
            function () use ($model): array {
                $rows = DB::table('taste_design_embeddings as emb')
                    ->join('taste_designs as d', 'd.id', '=', 'emb.design_id')
                    ->whereNull('d.deleted_at')
                    ->where('emb.kind', EmbeddingKind::Image->value)
                    ->where('emb.model', $model)
                    ->select(['emb.design_id', 'emb.dims', 'emb.vector'])
                    ->orderBy('emb.design_id')
                    ->get();

                $vectors = [];
                $dims = 0;

                foreach ($rows as $row) {
                    $blob = $row->vector;
                    if (! is_string($blob) || $blob === '') {
                        continue;
                    }

                    $rowDims = (int) $row->dims;
                    $vector = EmbeddingVector::fromBinary($blob, $rowDims);

                    if ($vector->norm() === 0.0) {
                        continue;
                    }

                    $normalized = $vector->normalized();
                    $dims = $dims === 0 ? $normalized->dims() : $dims;
                    $vectors[(string) $row->design_id] = $normalized->toBinary();
                }

                return [
                    'dims' => $dims,
                    'vectors' => $vectors,
                ];
            },
        );

        $matrix = [];
        $rawDims = $cached['dims'] ?? 0;
        $dims = is_int($rawDims) ? $rawDims : 0;
        $rawVectors = $cached['vectors'] ?? [];

        if ($dims > 0 && is_array($rawVectors)) {
            foreach ($rawVectors as $designId => $binary) {
                if (! is_string($binary) || $binary === '') {
                    continue;
                }

                $matrix[(string) $designId] = EmbeddingVector::fromBinary($binary, $dims);
            }
        }

        $this->memoryCache[$model] = $matrix;

        return $matrix;
    }

    /**
     * Find the most visually similar non-deleted designs using image cosine similarity.
     *
     * When no image embedding exists (ember-only mode defers embeddings),
     * falls back to tag/measurement similarity (`similarity_kind = tags`)
     * so the library views stay useful until `taste:reembed` backfills.
     *
     * @return list<array{design: Design, similarity: float, similarity_kind: string}>
     */
    public function similarTo(Design $design, ?int $limit = null): array
    {
        $limit ??= max(1, (int) config('taste.curation.similar_designs_limit', 8));

        /** @var DesignEmbedding|null $targetEmbedding */
        $targetEmbedding = $design->embeddings()
            ->where('kind', EmbeddingKind::Image->value)
            ->orderByRaw('CASE WHEN model = ? THEN 0 ELSE 1 END', [(string) config('taste.embeddings.model')])
            ->first();

        if ($targetEmbedding === null || $targetEmbedding->vector === '') {
            return $this->tagSimilarTo($design, $limit);
        }

        $targetVector = $targetEmbedding->toVector();
        if ($targetVector->norm() === 0.0) {
            return $this->tagSimilarTo($design, $limit);
        }

        $matrix = $this->matrixForModel($targetEmbedding->model);
        if ($matrix === []) {
            return $this->tagSimilarTo($design, $limit);
        }

        $scores = [];
        foreach ($matrix as $candidateId => $candidateVector) {
            if ($candidateId === $design->id || $candidateVector->dims() !== $targetVector->dims()) {
                continue;
            }

            $scores[$candidateId] = $targetVector->cosine($candidateVector);
        }

        if ($scores === []) {
            return [];
        }

        arsort($scores, SORT_NUMERIC);
        $topScores = array_slice($scores, 0, $limit, true);

        $designs = Design::query()
            ->with(['currentCapture', 'source'])
            ->whereIn('id', array_keys($topScores))
            ->get()
            ->keyBy('id');

        $results = [];
        foreach ($topScores as $candidateId => $similarity) {
            $candidate = $designs->get($candidateId);
            if ($candidate === null) {
                continue;
            }

            $results[] = [
                'design' => $candidate,
                'similarity' => round($similarity, 4),
                'similarity_kind' => 'embeddings',
            ];
        }

        return $results;
    }

    /**
     * Tag/measurement similarity fallback used when image embeddings are
     * unavailable (ember-only deferred embeddings). Scores each published
     * candidate by mean per-attribute agreement: choice distribution overlap,
     * score/tag probability distance, and measured-value relative distance.
     *
     * @return list<array{design: Design, similarity: float, similarity_kind: string}>
     */
    private function tagSimilarTo(Design $design, int $limit): array
    {
        /** @var TaxonomyQueryService $taxonomy */
        $taxonomy = app(TaxonomyQueryService::class);
        $version = $taxonomy->currentVersion();
        $definitions = TaxonomyAttribute::query()->forVersion($version)->ordered()->get();

        if ($definitions->isEmpty()) {
            return [];
        }

        $design->loadMissing([
            'attributes' => static fn ($q) => $q->where('taxonomy_version', $version),
            'currentCapture',
        ]);

        $target = $this->effectiveByKey($taxonomy, $design, $definitions, $version);
        if ($target === []) {
            return [];
        }

        $candidates = Design::query()
            ->where('status', DesignStatus::Published->value)
            ->where('id', '!=', $design->id)
            ->orderByDesc('updated_at')
            ->limit(800)
            ->with([
                'currentCapture',
                'attributes' => static fn ($q) => $q->where('taxonomy_version', $version),
            ])
            ->get();

        $scores = [];

        foreach ($candidates as $candidate) {
            $other = $this->effectiveByKey($taxonomy, $candidate, $definitions, $version);
            $similarity = $this->tagSimilarity($target, $other, $definitions);

            if ($similarity !== null) {
                $scores[$candidate->id] = $similarity;
            }
        }

        if ($scores === []) {
            return [];
        }

        arsort($scores, SORT_NUMERIC);

        $byId = $candidates->keyBy('id');
        $results = [];

        foreach (array_slice($scores, 0, $limit, true) as $candidateId => $similarity) {
            $candidate = $byId->get($candidateId);

            if ($candidate instanceof Design) {
                $results[] = [
                    'design' => $candidate,
                    'similarity' => round($similarity, 4),
                    'similarity_kind' => 'tags',
                ];
            }
        }

        return $results;
    }

    /**
     * @param  EloquentCollection<int, TaxonomyAttribute>  $definitions
     * @return array<string, array{value: mixed, distribution: array<string, float>|null, kind: string, scale: array<string, mixed>|null}>
     */
    private function effectiveByKey(TaxonomyQueryService $taxonomy, Design $design, EloquentCollection $definitions, int $version): array
    {
        $resolved = $taxonomy->resolveEffectiveAttributes($design, $definitions, $version);
        $measured = is_array($design->currentCapture?->measured) ? $design->currentCapture->measured : [];
        $byKey = [];

        foreach ($resolved as $row) {
            if (! is_string($row['key'] ?? null)) {
                continue;
            }

            $value = $row['effective_value'] ?? null;
            $distribution = is_array($row['effective_distribution'] ?? null) ? $row['effective_distribution'] : null;

            if ($value === null && $distribution === null && ($row['kind'] ?? null) === AttributeKind::Measured->value) {
                $fallback = $measured[$row['key']] ?? null;
                $value = is_numeric($fallback) ? $fallback : null;
            }

            if ($value === null && $distribution === null) {
                continue;
            }

            $byKey[$row['key']] = [
                'value' => $value,
                'distribution' => $distribution !== null
                    ? array_map(static fn (mixed $p): float => is_numeric($p) ? (float) $p : 0.0, $distribution)
                    : null,
                'kind' => (string) ($row['kind'] ?? ''),
                'scale' => is_array($row['scale'] ?? null) ? $row['scale'] : null,
            ];
        }

        return $byKey;
    }

    /**
     * @param  array<string, array{value: mixed, distribution: array<string, float>|null, kind: string, scale: array<string, mixed>|null}>  $a
     * @param  array<string, array{value: mixed, distribution: array<string, float>|null, kind: string, scale: array<string, mixed>|null}>  $b
     * @param  EloquentCollection<int, TaxonomyAttribute>  $definitions
     */
    private function tagSimilarity(array $a, array $b, EloquentCollection $definitions): ?float
    {
        $total = 0.0;
        $compared = 0;
        $definitionByKey = $definitions->keyBy('key');

        foreach ($a as $key => $entryA) {
            $entryB = $b[$key] ?? null;
            if ($entryB === null) {
                continue;
            }

            $definition = $definitionByKey->get($key);
            $kind = $definition instanceof TaxonomyAttribute ? $definition->kind->value : $entryA['kind'];
            $sim = $this->attributeSimilarity($kind, $entryA, $entryB);

            if ($sim !== null) {
                $total += $sim;
                $compared++;
            }
        }

        return $compared > 0 ? $total / $compared : null;
    }

    /**
     * @param  array{value: mixed, distribution: array<string, float>|null, kind: string, scale: array<string, mixed>|null}  $a
     * @param  array{value: mixed, distribution: array<string, float>|null, kind: string, scale: array<string, mixed>|null}  $b
     */
    private function attributeSimilarity(string $kind, array $a, array $b): ?float
    {
        if ($kind === AttributeKind::Choice->value) {
            if ($a['distribution'] !== null && $b['distribution'] !== null) {
                $overlap = 0.0;
                foreach ($a['distribution'] as $option => $p) {
                    $overlap += min($p, $b['distribution'][$option] ?? 0.0);
                }

                return max(0.0, min(1.0, $overlap));
            }

            return $a['value'] !== null && $a['value'] === $b['value'] ? 1.0 : 0.0;
        }

        if ($kind === AttributeKind::Score->value) {
            $expectedA = $this->expectedScore($a);
            $expectedB = $this->expectedScore($b);

            if ($expectedA === null || $expectedB === null) {
                return null;
            }

            $min = (float) ($a['scale']['min'] ?? 1);
            $max = (float) ($a['scale']['max'] ?? 5);
            $range = max(0.0001, $max - $min);

            return max(0.0, 1.0 - abs($expectedA - $expectedB) / $range);
        }

        if ($kind === AttributeKind::Tag->value) {
            $pA = $a['distribution']['yes'] ?? (is_numeric($a['value']) ? (float) $a['value'] : null);
            $pB = $b['distribution']['yes'] ?? (is_numeric($b['value']) ? (float) $b['value'] : null);

            if ($pA === null || $pB === null) {
                return null;
            }

            return max(0.0, 1.0 - abs((float) $pA - (float) $pB));
        }

        // Measured numeric: relative distance, capped at [0, 1].
        if (! is_numeric($a['value']) || ! is_numeric($b['value'])) {
            return null;
        }

        $va = (float) $a['value'];
        $vb = (float) $b['value'];
        $denominator = max(abs($va), abs($vb), 1.0);

        return max(0.0, 1.0 - abs($va - $vb) / $denominator);
    }

    /**
     * @param  array{value: mixed, distribution: array<string, float>|null, kind: string, scale: array<string, mixed>|null}  $entry
     */
    private function expectedScore(array $entry): ?float
    {
        if ($entry['distribution'] !== null && $entry['distribution'] !== []) {
            $expected = 0.0;
            foreach ($entry['distribution'] as $level => $p) {
                if (is_numeric($level)) {
                    $expected += (float) $level * $p;
                }
            }

            return $expected;
        }

        return is_numeric($entry['value']) ? (float) $entry['value'] : null;
    }

    public function invalidate(?string $model = null): void
    {
        if ($model !== null && $model !== '') {
            unset($this->memoryCache[$model]);
            Cache::forget($this->cacheKey($model));

            return;
        }

        $knownModels = array_unique(array_filter([
            (string) config('taste.embeddings.model'),
            ...array_keys($this->memoryCache),
            ...DesignEmbedding::query()->distinct()->pluck('model')->all(),
        ]));

        foreach ($knownModels as $knownModel) {
            unset($this->memoryCache[$knownModel]);
            Cache::forget($this->cacheKey((string) $knownModel));
        }
    }

    private function cacheKey(string $model): string
    {
        return self::CACHE_KEY_PREFIX.sha1($model);
    }
}
