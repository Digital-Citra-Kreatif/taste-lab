<?php

declare(strict_types=1);

namespace TasteLab\Ai\Listeners;

use Illuminate\Support\Facades\Schema;
use TasteLab\Ai\Logging\AiCallLogger;
use TasteLab\Decisions\Events\DecisionAttempted;

/**
 * Logs every Decisions API attempt (including retries and fallbacks) into taste_ai_calls.
 */
final class LogDecisionAttempt
{
    public function __construct(private readonly AiCallLogger $logger) {}

    public function handle(DecisionAttempted $event): void
    {
        if (! $this->tableReady()) {
            return;
        }

        $metadata = $event->request->metadata;

        $task = is_string($metadata['task'] ?? null) && $metadata['task'] !== ''
            ? $metadata['task']
            : 'decisions';

        $tier = is_string($metadata['tier'] ?? null) && $metadata['tier'] !== ''
            ? $metadata['tier']
            : 'decisions';

        $scope = is_string($metadata['scope'] ?? null) && $metadata['scope'] !== ''
            ? $metadata['scope']
            : null;

        $relatedType = is_string($metadata['related_type'] ?? null) ? $metadata['related_type'] : null;
        $relatedId = isset($metadata['related_id']) && is_scalar($metadata['related_id'])
            ? (string) $metadata['related_id']
            : null;
        $projectId = isset($metadata['project_id']) && is_scalar($metadata['project_id'])
            ? (string) $metadata['project_id']
            : null;

        $promptBody = is_string($metadata['prompt_body'] ?? null) ? $metadata['prompt_body'] : null;
        $responseBody = $event->response !== null
            ? (json_encode($event->response->toArray(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: null)
            : null;

        $this->logger->record(
            task: $task,
            tier: $tier,
            provider: 'openrouter',
            model: $event->model,
            attempt: $event->attempt,
            success: $event->success,
            statusCode: $event->statusCode,
            errorClass: $event->errorClass,
            errorMessage: $event->errorMessage,
            inputTokens: $event->inputTokens ?? 0,
            outputTokens: $event->outputTokens ?? 0,
            cachedTokens: $event->cachedTokens,
            costUsd: $event->cost,
            latencyMs: (int) round($event->latencyMs),
            relatedType: $relatedType,
            relatedId: $relatedId,
            projectId: $projectId,
            scope: $scope,
            promptBody: $promptBody,
            responseBody: $responseBody,
            meta: $event->responseId !== null ? ['response_id' => $event->responseId] : null,
        );
    }

    private function tableReady(): bool
    {
        try {
            return Schema::hasTable('taste_ai_calls');
        } catch (\Throwable) {
            return false;
        }
    }
}
