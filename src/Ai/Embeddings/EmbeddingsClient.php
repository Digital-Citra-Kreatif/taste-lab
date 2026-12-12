<?php

declare(strict_types=1);

namespace TasteLab\Ai\Embeddings;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use TasteLab\Ai\Budgets\BudgetGuard;
use TasteLab\Ai\Config\AiProfile;
use TasteLab\Ai\Exceptions\EmbeddingsException;
use TasteLab\Ai\Logging\AiCallLogger;
use Throwable;

/**
 * OpenRouter embeddings client supporting both text and image inputs for config('taste.embeddings').
 * Never falls back to another model at request time (SPEC §11.1).
 */
class EmbeddingsClient
{
    public function __construct(
        private readonly AiCallLogger $logger,
        private readonly BudgetGuard $budgets,
    ) {}

    /**
     * Embed a text string using the configured embeddings model.
     *
     * @throws EmbeddingsException
     */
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

        return $this->send(
            input: $text,
            task: $task,
            promptPreview: $text,
            related: $related,
            projectId: $projectId,
            scope: $scope,
            timeout: $timeout,
        );
    }

    /**
     * Embed an image (file path, data URL, or HTTP/HTTPS URL) via OpenRouter multimodal embeddings.
     *
     * @throws EmbeddingsException
     */
    public function embedImage(
        string $image,
        string $task = 'embed_image',
        ?Model $related = null,
        ?string $projectId = null,
        ?string $scope = null,
        ?int $timeout = null,
    ): EmbeddingResult {
        $url = $this->resolveImageUrl($image);

        return $this->send(
            input: [
                [
                    'content' => [
                        [
                            'type' => 'image_url',
                            'image_url' => ['url' => $url],
                        ],
                    ],
                ],
            ],
            task: $task,
            promptPreview: '[image] '.(str_starts_with($image, 'data:') ? '[data-url]' : $image),
            related: $related,
            projectId: $projectId,
            scope: $scope,
            timeout: $timeout,
        );
    }

    /**
     * @param  string|array<int, mixed>  $input
     */
    private function send(
        string|array $input,
        string $task,
        string $promptPreview,
        ?Model $related,
        ?string $projectId,
        ?string $scope,
        ?int $timeout,
    ): EmbeddingResult {
        // Ember-only mode: Meta has no embedding model. Fail fast with a
        // *deferred* signal (no HTTP call, no budget spend) so callers can
        // skip gracefully instead of burning time on OpenRouter 402s.
        if (AiProfile::isEmberOnly()) {
            throw new EmbeddingsException(AiProfile::deferredEmbeddingsMessage());
        }

        $this->budgets->assertWithinBudget($scope ?? $task, $projectId);

        $provider = (string) config('taste.embeddings.provider', 'openrouter');
        $model = (string) config('taste.embeddings.model', 'google/gemini-embedding-2');
        $apiKey = (string) config("taste.providers.{$provider}.key", '');
        $baseUrl = rtrim((string) config("taste.providers.{$provider}.url", 'https://openrouter.ai/api/v1'), '/');

        if (trim($apiKey) === '') {
            throw new EmbeddingsException("API key for embeddings provider [{$provider}] is not configured.");
        }

        $timeoutSeconds = $timeout ?? (int) config('taste.ai.timeout_seconds', 60);
        $reservationId = $this->budgets->reserve($scope ?? $task, $projectId);
        $startedAt = hrtime(true);

        try {
            /** @var Response $response */
            $response = Http::baseUrl($baseUrl)
                ->withToken($apiKey)
                ->acceptJson()
                ->asJson()
                ->timeout($timeoutSeconds)
                ->throw()
                ->post('embeddings', [
                    'model' => $model,
                    'input' => $input,
                ]);

            $latencyMs = $this->elapsedMs($startedAt);
            $json = $response->json();

            if (! is_array($json) || isset($json['error'])) {
                $message = is_array($json['error'] ?? null)
                    ? (string) ($json['error']['message'] ?? 'OpenRouter embeddings error')
                    : 'Invalid JSON response from embeddings endpoint.';

                throw new EmbeddingsException($message, $response->status());
            }

            $rawVector = $json['data'][0]['embedding'] ?? null;
            if (! is_array($rawVector) || $rawVector === []) {
                throw new EmbeddingsException('Embeddings response did not contain a valid embedding vector.', $response->status());
            }

            $vector = [];
            foreach ($rawVector as $value) {
                if (! is_numeric($value)) {
                    throw new EmbeddingsException('Embeddings response vector contained non-numeric values.', $response->status());
                }
                $vector[] = (float) $value;
            }

            $resolvedModel = is_string($json['model'] ?? null) && $json['model'] !== '' ? $json['model'] : $model;
            $inputTokens = (int) ($json['usage']['prompt_tokens'] ?? $json['usage']['total_tokens'] ?? 0);
            $costUsd = AiCallLogger::extractCost($response);

            $this->logger->record(
                task: $task,
                tier: 'embed',
                provider: $provider,
                model: $resolvedModel,
                attempt: 1,
                success: true,
                statusCode: $response->status(),
                inputTokens: $inputTokens,
                outputTokens: 0,
                costUsd: $costUsd,
                latencyMs: $latencyMs,
                related: $related,
                projectId: $projectId,
                scope: $scope,
                promptBody: $promptPreview,
            );

            $this->budgets->settle($reservationId, $costUsd);

            return new EmbeddingResult(
                vector: $vector,
                model: $resolvedModel,
                dims: count($vector),
                inputTokens: $inputTokens,
                costUsd: $costUsd,
                latencyMs: $latencyMs,
            );
        } catch (Throwable $e) {
            $latencyMs = $this->elapsedMs($startedAt);
            $statusCode = $e instanceof RequestException
                ? $e->response->status()
                : ($e instanceof EmbeddingsException ? $e->statusCode : null);

            $this->logger->record(
                task: $task,
                tier: 'embed',
                provider: $provider,
                model: $model,
                attempt: 1,
                success: false,
                statusCode: $statusCode,
                errorClass: $e::class,
                errorMessage: $e->getMessage(),
                latencyMs: $latencyMs,
                related: $related,
                projectId: $projectId,
                scope: $scope,
                promptBody: $promptPreview,
            );

            $this->budgets->releaseReservation($reservationId);

            if ($e instanceof EmbeddingsException) {
                throw $e;
            }

            throw new EmbeddingsException(
                "Embeddings request failed for model [{$model}]: {$e->getMessage()}",
                $statusCode,
                $e,
            );
        }
    }

    private function resolveImageUrl(string $image): string
    {
        if (str_starts_with($image, 'data:') || str_starts_with($image, 'https://') || str_starts_with($image, 'http://')) {
            return $image;
        }

        if (! is_file($image) || ! is_readable($image)) {
            throw new InvalidArgumentException("Embedding image file does not exist or is not readable: [{$image}].");
        }

        $contents = file_get_contents($image);
        if ($contents === false || $contents === '') {
            throw new InvalidArgumentException("Embedding image file is empty: [{$image}].");
        }

        $extension = strtolower(pathinfo($image, PATHINFO_EXTENSION));
        $mime = match ($extension) {
            'png' => 'image/png',
            'jpg', 'jpeg' => 'image/jpeg',
            'webp' => 'image/webp',
            'gif' => 'image/gif',
            default => (string) (mime_content_type($image) ?: 'image/png'),
        };

        return "data:{$mime};base64,".base64_encode($contents);
    }

    private function elapsedMs(int $startedAtNs): int
    {
        return (int) round((hrtime(true) - $startedAtNs) / 1_000_000);
    }
}
