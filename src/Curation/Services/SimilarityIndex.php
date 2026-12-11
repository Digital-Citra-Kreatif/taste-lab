<?php

declare(strict_types=1);

namespace TasteLab\Curation\Services;

use App\Enums\Taste\DesignStatus;
use App\Enums\Taste\EmbeddingKind;
use App\Models\Taste\DesignEmbedding;
use App\Support\Taste\EmbeddingVector;
use Illuminate\Support\Facades\Cache;

/**
 * Cached library image embedding index for fast cosine similarity lookups (SPEC §6.6).
 */
final class SimilarityIndex
{
    /**
     * Find nearest designs by cosine similarity for a given embedding model.
     *
     * @return list<array{design_id: string, similarity: float}>
     */
    public function findNearest(
        EmbeddingVector $query,
        string $model,
        ?string $excludeDesignId = null,
        int $limit = 5,
        bool $publishedOnly = true,
    ): array {
        $entries = $this->loadMatrix($model, $publishedOnly);
        $scored = [];
        $queryNorm = $query->normalized();

        foreach ($entries as $entry) {
            if ($excludeDesignId !== null && $entry['design_id'] === $excludeDesignId) {
                continue;
            }

            if ($entry['dims'] !== $queryNorm->dims()) {
                continue;
            }

            $vec = EmbeddingVector::fromBinary($entry['vector'], $entry['dims']);
            $similarity = max(-1.0, min(1.0, $queryNorm->dot($vec)));

            $scored[] = [
                'design_id' => $entry['design_id'],
                'similarity' => $similarity,
            ];
        }

        usort($scored, static fn (array $a, array $b): int => $b['similarity'] <=> $a['similarity']);

        return array_slice($scored, 0, max(1, $limit));
    }

    public function invalidate(?string $model = null): void
    {
        $models = $model !== null
            ? [$model]
            : [(string) config('taste.embeddings.model', 'google/gemini-embedding-2')];

        foreach ($models as $m) {
            Cache::forget($this->cacheKey($m, true));
            Cache::forget($this->cacheKey($m, false));
        }
    }

    /**
     * @return list<array{design_id: string, dims: int, vector: string}>
     */
    private function loadMatrix(string $model, bool $publishedOnly): array
    {
        /** @var list<array{design_id: string, dims: int, vector: string}> $rows */
        $rows = Cache::remember($this->cacheKey($model, $publishedOnly), now()->addMinutes(30), function () use ($model, $publishedOnly): array {
            $query = DesignEmbedding::query()
                ->kind(EmbeddingKind::Image)
                ->forModel($model)
                ->whereHas('design', function ($q) use ($publishedOnly): void {
                    if ($publishedOnly) {
                        $q->where('status', DesignStatus::Published->value);
                    } else {
                        $q->whereNotIn('status', [DesignStatus::Rejected->value, DesignStatus::Duplicate->value]);
                    }
                });

            $matrix = [];
            foreach ($query->cursor() as $embedding) {
                try {
                    $normalized = $embedding->toVector()->normalized();
                    $matrix[] = [
                        'design_id' => $embedding->design_id,
                        'dims' => $normalized->dims(),
                        'vector' => $normalized->toBinary(),
                    ];
                } catch (\Throwable) {
                    // Skip malformed or zero-norm vectors
                }
            }

            return $matrix;
        });

        return $rows;
    }

    private function cacheKey(string $model, bool $publishedOnly): string
    {
        return 'taste:curation:similarity-index:'.sha1($model).':'.($publishedOnly ? 'published' : 'active');
    }
}
