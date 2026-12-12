<?php

declare(strict_types=1);

namespace TasteLab\Curation\Services;

use App\Enums\Taste\EmbeddingKind;
use App\Models\Taste\Design;
use App\Models\Taste\DesignCapture;
use App\Models\Taste\DesignEmbedding;
use App\Support\Taste\EmbeddingVector;
use Illuminate\Support\Collection;
use TasteLab\Ai\Config\AiProfile;
use TasteLab\Ai\Embeddings\EmbeddingsClient;
use TasteLab\Ai\Models\AiCall;
use TasteLab\Ai\Support\AiCache;
use TasteLab\Curation\Exceptions\CurationException;

/**
 * Generates and stores float32 image + text embeddings per design (SPEC §6.6 step 3).
 */
final class EmbeddingService
{
    public function __construct(
        private readonly EmbeddingsClient $embeddings,
        private readonly SimilarityIndex $similarityIndex,
    ) {}

    /**
     * True while embeddings are deferred (ember-only mode: no Meta embedding
     * model). Deferred designs still flow through describe/tag/quality and
     * publish normally; `taste:reembed` backfills vectors after the profile
     * returns to `multi`.
     */
    public function isDeferred(): bool
    {
        return AiProfile::isEmberOnly();
    }

    /**
     * @param  'all'|'image'|'text'  $which
     * @return Collection<int, DesignEmbedding>
     */
    public function embed(
        Design $design,
        ?DesignCapture $capture = null,
        string $which = 'all',
        bool $force = false,
    ): Collection {
        // Deferred, not failed: no rows, no exception, no retry pressure.
        if ($this->isDeferred()) {
            return new Collection;
        }

        $capture ??= $design->currentCapture;
        if (! $capture instanceof DesignCapture) {
            throw new CurationException("Design [{$design->id}] has no capture to embed.");
        }

        $model = (string) config('taste.embeddings.model', 'google/gemini-embedding-2');
        $saved = new Collection;

        if ($which === 'all' || $which === 'image') {
            $saved->push($this->embedImage($design, $capture, $model, $force));
        }

        if ($which === 'all' || $which === 'text') {
            $textRecord = $this->embedText($design, $capture, $model, $force);
            if ($textRecord !== null) {
                $saved->push($textRecord);
            }
        }

        return $saved;
    }

    private function embedImage(Design $design, DesignCapture $capture, string $model, bool $force): DesignEmbedding
    {
        if (! $force) {
            $existing = DesignEmbedding::query()
                ->where('design_id', $design->id)
                ->where('capture_id', $capture->id)
                ->where('kind', EmbeddingKind::Image->value)
                ->where('model', $model)
                ->first();

            if ($existing instanceof DesignEmbedding) {
                return $existing;
            }
        }

        $foldPath = CaptureService::resolveFoldPngPath($capture);
        if ($foldPath === null || ! is_file($foldPath)) {
            throw new CurationException("Fold screenshot missing for design [{$design->id}] capture [{$capture->id}].");
        }

        $run = function () use ($design, $foldPath): array {
            $result = $this->embeddings->embedImage(
                image: $foldPath,
                task: 'embed_image',
                related: $design,
                scope: AiCall::SCOPE_CURATION,
            );

            return [
                'vector' => $result->vector,
                'model' => $result->model,
                'dims' => $result->dims,
            ];
        };

        /** @var array{vector: list<float>, model: string, dims: int} $data */
        $data = $force
            ? $run()
            : AiCache::rememberEmbedding($capture->id, EmbeddingKind::Image->value, $model, $run);

        $vector = EmbeddingVector::fromArray($data['vector']);

        $record = DesignEmbedding::query()->updateOrCreate(
            [
                'design_id' => $design->id,
                'kind' => EmbeddingKind::Image->value,
                'model' => $data['model'],
            ],
            [
                'capture_id' => $capture->id,
                'dims' => $vector->dims(),
                'vector' => $vector->toBinary(),
            ],
        );

        $this->similarityIndex->invalidate($data['model']);

        return $record;
    }

    private function embedText(Design $design, DesignCapture $capture, string $model, bool $force): ?DesignEmbedding
    {
        if (! $force) {
            $existing = DesignEmbedding::query()
                ->where('design_id', $design->id)
                ->where('capture_id', $capture->id)
                ->where('kind', EmbeddingKind::Text->value)
                ->where('model', $model)
                ->first();

            if ($existing instanceof DesignEmbedding) {
                return $existing;
            }
        }

        $parts = array_filter([
            is_string($design->headline_summary) ? trim($design->headline_summary) : null,
            is_string($design->description) ? trim($design->description) : null,
        ], static fn (?string $v): bool => $v !== null && $v !== '');

        if ($parts === []) {
            return null;
        }

        $text = implode("\n\n", $parts);

        $run = function () use ($design, $text): array {
            $result = $this->embeddings->embedText(
                text: $text,
                task: 'embed_text',
                related: $design,
                scope: AiCall::SCOPE_CURATION,
            );

            return [
                'vector' => $result->vector,
                'model' => $result->model,
                'dims' => $result->dims,
            ];
        };

        /** @var array{vector: list<float>, model: string, dims: int} $data */
        $data = $force
            ? $run()
            : AiCache::rememberEmbedding($capture->id, EmbeddingKind::Text->value, $model, $run);

        $vector = EmbeddingVector::fromArray($data['vector']);

        return DesignEmbedding::query()->updateOrCreate(
            [
                'design_id' => $design->id,
                'kind' => EmbeddingKind::Text->value,
                'model' => $data['model'],
            ],
            [
                'capture_id' => $capture->id,
                'dims' => $vector->dims(),
                'vector' => $vector->toBinary(),
            ],
        );
    }
}
