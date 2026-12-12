<?php

declare(strict_types=1);

namespace TasteLab\Ai\Fake;

use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use TasteLab\Ai\Embeddings\EmbeddingResult;
use TasteLab\Ai\Embeddings\EmbeddingsClient;
use TasteLab\Ai\Logging\AiCallLogger;

/**
 * Deterministic offline embeddings (TASTE_FAKE_AI demo mode).
 *
 * The same input always yields the same normalized vector, so a demo
 * library stays internally consistent (diversity, clusters and the
 * clone check all compare vectors from this client). The configured
 * embedding model name is reported so existing lookups by model keep
 * working; re-run `php artisan taste:reembed` after topping up real
 * credits to replace the demo vectors.
 */
class FakeEmbeddingsClient extends EmbeddingsClient
{
    public function __construct(
        private readonly ?AiCallLogger $logger = null,
    ) {
        // Intentionally does not call the parent constructor.
    }

    public function embedText(
        string $text,
        string $task = 'embed_text',
        ?Model $related = null,
        ?string $projectId = null,
        ?string $scope = null,
        ?int $timeout = null,
    ): EmbeddingResult {
        if (trim($text) === '') {
            throw new InvalidArgumentException('Embedding text input must not be empty.');
        }

        $vector = $this->vectorFor('text:'.$text);
        $this->log($task, $related, $projectId, $scope, $text);

        return $this->result($vector);
    }

    public function embedImage(
        string $image,
        string $task = 'embed_image',
        ?Model $related = null,
        ?string $projectId = null,
        ?string $scope = null,
        ?int $timeout = null,
    ): EmbeddingResult {
        $seed = str_starts_with($image, 'data:')
            ? 'image-data:'.hash('sha256', $image)
            : (is_file($image) ? 'image-file:'.(hash_file('sha256', $image) ?: $image) : 'image:'.$image);

        $vector = $this->vectorFor($seed);
        $this->log($task, $related, $projectId, $scope, '[image] '.(str_starts_with($image, 'data:') ? '[data-url]' : $image));

        return $this->result($vector);
    }

    /**
     * @param  list<float>  $vector
     */
    private function result(array $vector): EmbeddingResult
    {
        return new EmbeddingResult(
            vector: $vector,
            model: (string) config('taste.embeddings.model', 'google/gemini-embedding-2'),
            dims: count($vector),
            inputTokens: 0,
            costUsd: 0.0,
            latencyMs: 1,
        );
    }

    private function log(string $task, ?Model $related, ?string $projectId, ?string $scope, string $prompt): void
    {
        if ($this->logger === null) {
            return;
        }

        $this->logger->record(
            task: $task,
            tier: 'embed',
            provider: 'fake',
            model: (string) config('taste.embeddings.model', 'google/gemini-embedding-2'),
            attempt: 1,
            success: true,
            statusCode: 200,
            costUsd: 0.0,
            latencyMs: 1,
            related: $related,
            projectId: $projectId,
            scope: $scope,
            promptBody: $prompt,
            meta: ['fake_ai' => true],
        );
    }

    /**
     * @return list<float>
     */
    private function vectorFor(string $seed): array
    {
        $dims = max(4, (int) config('taste.demo.embedding_dims', 32));
        $values = [];
        $counter = 0;

        while (count($values) < $dims) {
            $bytes = hash('sha256', $seed.'#'.$counter, true);
            $counter++;

            foreach (unpack('V8', $bytes) ?: [] as $uint) {
                $values[] = ((float) $uint / 4294967295.0) * 2.0 - 1.0;

                if (count($values) >= $dims) {
                    break;
                }
            }
        }

        $norm = 0.0;
        foreach ($values as $value) {
            $norm += $value * $value;
        }
        $norm = sqrt($norm);

        if ($norm <= 0.0) {
            return array_fill(0, $dims, 0.0);
        }

        return array_map(static fn (float $v): float => $v / $norm, $values);
    }
}
