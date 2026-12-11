<?php

declare(strict_types=1);

namespace TasteLab\Ai\Logging;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;
use TasteLab\Ai\Models\AiCall;

/**
 * Persists per-attempt telemetry into taste_ai_calls (SPEC §11.4).
 */
final class AiCallLogger
{
    private const int MAX_BODY_CHARS = 65_535;

    /** @var list<string> */
    private const array CURATION_TASKS = [
        'firecrawl',
        'describe',
        'tag',
        'quality_gate',
        'embed',
        'embed_image',
        'embed_text',
        'font_classify',
        'curation',
    ];

    /** @var list<string> */
    private const array CREATE_TASKS = [
        'create_brief',
        'create_tokens',
        'create_direction',
        'create_image',
        'clone_check',
        'tag_direction',
        'create',
    ];

    /** @var list<string> */
    private const array EVALUATION_TASKS = [
        'comment_parse',
        'profile_write',
        'round_summary',
        'evaluation',
    ];

    /**
     * @param  array<string, mixed>|null  $meta
     */
    public function record(
        string $task,
        string $tier,
        string $provider,
        string $model,
        int $attempt,
        bool $success,
        ?int $statusCode = null,
        ?string $errorClass = null,
        ?string $errorMessage = null,
        int $inputTokens = 0,
        int $outputTokens = 0,
        ?int $cachedTokens = null,
        ?float $costUsd = null,
        int $latencyMs = 0,
        ?Model $related = null,
        ?string $relatedType = null,
        ?string $relatedId = null,
        ?string $projectId = null,
        ?string $scope = null,
        bool $uncalibrated = false,
        ?string $promptBody = null,
        ?string $responseBody = null,
        ?array $meta = null,
    ): AiCall {
        $storePrompts = (bool) config('taste.ai.store_prompts', false);

        return AiCall::query()->create([
            'task' => $task,
            'scope' => $scope ?? self::resolveScope($task, $tier),
            'tier' => $tier,
            'provider' => $provider,
            'model' => $model,
            'attempt' => max(1, $attempt),
            'success' => $success,
            'status_code' => $statusCode,
            'error_class' => $errorClass,
            'error_message' => $errorMessage !== null ? Str::limit(self::redact($errorMessage), 2000) : null,
            'input_tokens' => max(0, $inputTokens),
            'output_tokens' => max(0, $outputTokens),
            'cached_tokens' => $cachedTokens,
            'cost_usd' => $costUsd,
            'latency_ms' => max(0, $latencyMs),
            'related_type' => $related !== null ? $related->getMorphClass() : $relatedType,
            'related_id' => $related !== null ? (string) $related->getKey() : $relatedId,
            'project_id' => $projectId,
            'uncalibrated' => $uncalibrated,
            'prompt_body' => $storePrompts && $promptBody !== null ? self::sanitizeBody($promptBody) : null,
            'response_body' => $storePrompts && $responseBody !== null ? self::sanitizeBody($responseBody) : null,
            'meta' => $meta !== [] ? $meta : null,
        ]);
    }

    public static function resolveScope(string $task, ?string $tier = null): string
    {
        if (in_array($task, self::CURATION_TASKS, true) || str_starts_with($task, 'curation_') || str_starts_with($task, 'embed')) {
            return AiCall::SCOPE_CURATION;
        }

        if (in_array($task, self::CREATE_TASKS, true) || str_starts_with($task, 'create_') || in_array($tier, ['create', 'image'], true)) {
            return AiCall::SCOPE_CREATE;
        }

        if (in_array($task, self::EVALUATION_TASKS, true) || $tier === 'profile') {
            return AiCall::SCOPE_EVALUATION;
        }

        return AiCall::SCOPE_OTHER;
    }

    public static function extractCost(?Response $response): ?float
    {
        if ($response === null) {
            return null;
        }

        $cost = $response->json('usage.cost');

        return is_numeric($cost) ? (float) $cost : null;
    }

    public static function sanitizeBody(string $body): string
    {
        return Str::limit(self::redact($body), self::MAX_BODY_CHARS, '');
    }

    public static function redact(string $text): string
    {
        $redacted = preg_replace('/data:image\/[a-zA-Z0-9.+-]+;base64,[A-Za-z0-9+\/=]+/', '[base64-image]', $text) ?? $text;
        $redacted = preg_replace('/\bBearer\s+[A-Za-z0-9._\-]+/i', 'Bearer [REDACTED]', $redacted) ?? $redacted;
        $redacted = preg_replace('/\bsk-or-v1-[A-Za-z0-9]+/i', 'sk-or-v1-[REDACTED]', $redacted) ?? $redacted;

        return $redacted;
    }
}
