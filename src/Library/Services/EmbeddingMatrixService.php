<?php

declare(strict_types=1);

namespace TasteLab\Library\Services;

use App\Enums\Taste\EmbeddingKind;
use App\Models\Taste\Design;
use App\Models\Taste\DesignEmbedding;
use App\Support\Taste\EmbeddingVector;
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
     * @return list<array{design: Design, similarity: float}>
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
            return [];
        }

        $targetVector = $targetEmbedding->toVector();
        if ($targetVector->norm() === 0.0) {
            return [];
        }

        $matrix = $this->matrixForModel($targetEmbedding->model);
        if ($matrix === []) {
            return [];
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
            ];
        }

        return $results;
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
