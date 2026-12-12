<?php

declare(strict_types=1);

namespace TasteLab\Ai\Tiers;

use Closure;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\JsonSchema\Types\Type;
use InvalidArgumentException;
use Laravel\Ai\Ai;
use Laravel\Ai\Exceptions\AiException;
use Laravel\Ai\Exceptions\FailoverableException;
use Laravel\Ai\Exceptions\InvalidApiKeyException;
use Laravel\Ai\Files\Base64Image;
use Laravel\Ai\Files\Image as AiImage;
use Laravel\Ai\Files\LocalImage;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Responses\AgentResponse;
use Laravel\Ai\Responses\StructuredAgentResponse;
use TasteLab\Ai\Budgets\BudgetGuard;
use TasteLab\Ai\Exceptions\SchemaValidationException;
use TasteLab\Ai\Exceptions\TierCallFailedException;
use TasteLab\Ai\Logging\AiCallLogger;
use TasteLab\Ai\Models\AiCall;
use TasteLab\Ai\Support\ImageFormatConverter;
use Throwable;

/**
 * Runs tasks on a configured tier (cheap, profile, create, image) with:
 * - model chain failover (SPEC §11.3)
 * - timeouts
 * - structured JSON-schema output + one repair retry before failing over
 * - vision input (data URLs, HTTPS URLs, or local file paths)
 * - per-attempt logging to taste_ai_calls and budget guard checks.
 */
class TierClient
{
    public function __construct(
        private readonly ModelChain $chain,
        private readonly AiCallLogger $logger,
        private readonly BudgetGuard $budgets,
    ) {}

    /**
     * Run a plain text (or vision + text) task on a tier.
     *
     * @param  list<string|AiImage>  $images
     *
     * @throws TierCallFailedException|RequestException
     */
    public function run(
        string $tier,
        string $task,
        string $prompt,
        ?string $instructions = null,
        array $images = [],
        ?int $timeout = null,
        ?Model $related = null,
        ?string $projectId = null,
        ?string $scope = null,
    ): TierResponse {
        $this->budgets->assertWithinBudget($scope ?? $task, $projectId);
        $reservationId = $this->budgets->reserve($scope ?? $task, $projectId);
        $spendMarker = AiCall::query()->max('id');

        $timeoutSeconds = $timeout ?? (int) config('taste.ai.timeout_seconds', 60);
        $attachments = $this->resolveImages($images);
        $steps = $this->resolveSteps($tier, $timeoutSeconds);

        $attempt = 0;
        $failures = [];

        foreach ($steps as $step) {
            $attempt++;
            $startedAt = hrtime(true);

            try {
                $agent = new TierAgent($instructions ?? '', $timeoutSeconds);
                /** @var AgentResponse $response */
                $response = $agent->prompt(
                    prompt: $prompt,
                    attachments: $attachments,
                    provider: [$step['alias'] => $step['model']],
                    timeout: $timeoutSeconds,
                );

                $latencyMs = $this->elapsedMs($startedAt);
                $costUsd = AiCallLogger::extractCost($response->raw);

                $this->logger->record(
                    task: $task,
                    tier: $tier,
                    provider: $step['provider'],
                    model: $step['model'],
                    attempt: $attempt,
                    success: true,
                    statusCode: $response->raw?->status() ?? 200,
                    inputTokens: $response->usage->inputTokens,
                    outputTokens: $response->usage->outputTokens,
                    cachedTokens: $response->usage->cacheReadInputTokens,
                    costUsd: $costUsd,
                    latencyMs: $latencyMs,
                    related: $related,
                    projectId: $projectId,
                    scope: $scope,
                    promptBody: $prompt,
                    responseBody: $response->text,
                );

                $this->budgets->settle($reservationId, $this->actualSpendSince($spendMarker, $task));

                return new TierResponse(
                    tier: $tier,
                    provider: $step['provider'],
                    model: $step['model'],
                    attempt: $attempt,
                    text: $response->text,
                    inputTokens: $response->usage->inputTokens,
                    outputTokens: $response->usage->outputTokens,
                    cachedTokens: $response->usage->cacheReadInputTokens,
                    costUsd: $costUsd,
                    latencyMs: $latencyMs,
                );
            } catch (Throwable $e) {
                $latencyMs = $this->elapsedMs($startedAt);
                $statusCode = $this->statusCodeOf($e);

                $this->logger->record(
                    task: $task,
                    tier: $tier,
                    provider: $step['provider'],
                    model: $step['model'],
                    attempt: $attempt,
                    success: false,
                    statusCode: $statusCode,
                    errorClass: $e::class,
                    errorMessage: $e->getMessage(),
                    latencyMs: $latencyMs,
                    related: $related,
                    projectId: $projectId,
                    scope: $scope,
                    promptBody: $prompt,
                );

                if (! $this->isFailoverable($e)) {
                    $this->budgets->settle($reservationId, $this->actualSpendSince($spendMarker, $task));
                    throw $e;
                }

                $failures[] = [
                    'provider' => $step['provider'],
                    'model' => $step['model'],
                    'attempt' => $attempt,
                    'error' => $e,
                ];
            }
        }

        $this->budgets->settle($reservationId, $this->actualSpendSince($spendMarker, $task));

        throw new TierCallFailedException($tier, $failures);
    }

    /**
     * Run a structured JSON-schema task on a tier with one repair retry per model before failover.
     *
     * @param  array<string, Type>|(Closure(JsonSchema): array<string, Type>)  $schema
     * @param  list<string|AiImage>  $images
     * @param  (Closure(array<string, mixed>): list<string>)|null  $validator  Optional domain validation returning error messages
     *
     * @throws TierCallFailedException|RequestException
     */
    public function runStructured(
        string $tier,
        string $task,
        string $prompt,
        array|Closure $schema,
        ?string $instructions = null,
        array $images = [],
        ?Closure $validator = null,
        ?int $timeout = null,
        ?Model $related = null,
        ?string $projectId = null,
        ?string $scope = null,
        bool $uncalibrated = false,
    ): TierResponse {
        $this->budgets->assertWithinBudget($scope ?? $task, $projectId);
        $reservationId = $this->budgets->reserve($scope ?? $task, $projectId);
        $spendMarker = AiCall::query()->max('id');

        $timeoutSeconds = $timeout ?? (int) config('taste.ai.timeout_seconds', 60);
        $attachments = $this->resolveImages($images);
        $steps = $this->resolveSteps($tier, $timeoutSeconds);

        $attempt = 0;
        $failures = [];

        foreach ($steps as $step) {
            $attempt++;
            $startedAt = hrtime(true);
            $currentPrompt = $prompt;

            try {
                $agent = new StructuredTierAgent($schema, $instructions ?? '', $timeoutSeconds);
                /** @var StructuredAgentResponse $response */
                $response = $agent->prompt(
                    prompt: $prompt,
                    attachments: $attachments,
                    provider: [$step['alias'] => $step['model']],
                    timeout: $timeoutSeconds,
                );

                $latencyMs = $this->elapsedMs($startedAt);
                $costUsd = AiCallLogger::extractCost($response->raw);
                $structured = $response->toArray();
                $errors = $this->validateStructured($schema, $structured, $validator);

                if ($errors === []) {
                    $this->logger->record(
                        task: $task,
                        tier: $tier,
                        provider: $step['provider'],
                        model: $step['model'],
                        attempt: $attempt,
                        success: true,
                        statusCode: $response->raw?->status() ?? 200,
                        inputTokens: $response->usage->inputTokens,
                        outputTokens: $response->usage->outputTokens,
                        cachedTokens: $response->usage->cacheReadInputTokens,
                        costUsd: $costUsd,
                        latencyMs: $latencyMs,
                        related: $related,
                        projectId: $projectId,
                        scope: $scope,
                        uncalibrated: $uncalibrated,
                        promptBody: $prompt,
                        responseBody: $response->text,
                    );

                    $this->budgets->settle($reservationId, $this->actualSpendSince($spendMarker, $task));

                    return new TierResponse(
                        tier: $tier,
                        provider: $step['provider'],
                        model: $step['model'],
                        attempt: $attempt,
                        text: $response->text,
                        structured: $structured,
                        inputTokens: $response->usage->inputTokens,
                        outputTokens: $response->usage->outputTokens,
                        cachedTokens: $response->usage->cacheReadInputTokens,
                        costUsd: $costUsd,
                        latencyMs: $latencyMs,
                    );
                }

                // Log initial schema-invalid attempt, then attempt one repair retry on the same model.
                $schemaError = new SchemaValidationException($errors, $response->text);
                $this->logger->record(
                    task: $task,
                    tier: $tier,
                    provider: $step['provider'],
                    model: $step['model'],
                    attempt: $attempt,
                    success: false,
                    statusCode: $response->raw?->status() ?? 200,
                    errorClass: SchemaValidationException::class,
                    errorMessage: $schemaError->getMessage(),
                    inputTokens: $response->usage->inputTokens,
                    outputTokens: $response->usage->outputTokens,
                    cachedTokens: $response->usage->cacheReadInputTokens,
                    costUsd: $costUsd,
                    latencyMs: $latencyMs,
                    related: $related,
                    projectId: $projectId,
                    scope: $scope,
                    uncalibrated: $uncalibrated,
                    promptBody: $prompt,
                    responseBody: $response->text,
                    meta: ['repair_pending' => true],
                );

                // One repair retry on the same model.
                $attempt++;
                $repairStartedAt = hrtime(true);
                $startedAt = $repairStartedAt;
                $repairPrompt = $this->repairPrompt($errors);
                $currentPrompt = $repairPrompt;

                $repairAgent = (new StructuredTierAgent($schema, $instructions ?? '', $timeoutSeconds))
                    ->withMessages([
                        new UserMessage($prompt, $attachments),
                        new AssistantMessage($response->text),
                    ]);

                /** @var StructuredAgentResponse $repairResponse */
                $repairResponse = $repairAgent->prompt(
                    prompt: $repairPrompt,
                    provider: [$step['alias'] => $step['model']],
                    timeout: $timeoutSeconds,
                );

                $repairLatencyMs = $this->elapsedMs($repairStartedAt);
                $repairCostUsd = AiCallLogger::extractCost($repairResponse->raw);
                $repairStructured = $repairResponse->toArray();
                $repairErrors = $this->validateStructured($schema, $repairStructured, $validator);

                if ($repairErrors === []) {
                    $this->logger->record(
                        task: $task,
                        tier: $tier,
                        provider: $step['provider'],
                        model: $step['model'],
                        attempt: $attempt,
                        success: true,
                        statusCode: $repairResponse->raw?->status() ?? 200,
                        inputTokens: $repairResponse->usage->inputTokens,
                        outputTokens: $repairResponse->usage->outputTokens,
                        cachedTokens: $repairResponse->usage->cacheReadInputTokens,
                        costUsd: $repairCostUsd,
                        latencyMs: $repairLatencyMs,
                        related: $related,
                        projectId: $projectId,
                        scope: $scope,
                        uncalibrated: $uncalibrated,
                        promptBody: $repairPrompt,
                        responseBody: $repairResponse->text,
                        meta: ['repair_retry' => true],
                    );

                    $this->budgets->settle($reservationId, $this->actualSpendSince($spendMarker, $task));

                    return new TierResponse(
                        tier: $tier,
                        provider: $step['provider'],
                        model: $step['model'],
                        attempt: $attempt,
                        text: $repairResponse->text,
                        structured: $repairStructured,
                        inputTokens: $repairResponse->usage->inputTokens,
                        outputTokens: $repairResponse->usage->outputTokens,
                        cachedTokens: $repairResponse->usage->cacheReadInputTokens,
                        costUsd: $repairCostUsd,
                        latencyMs: $repairLatencyMs,
                    );
                }

                $repairException = new SchemaValidationException($repairErrors, $repairResponse->text);
                $this->logger->record(
                    task: $task,
                    tier: $tier,
                    provider: $step['provider'],
                    model: $step['model'],
                    attempt: $attempt,
                    success: false,
                    statusCode: $repairResponse->raw?->status() ?? 200,
                    errorClass: SchemaValidationException::class,
                    errorMessage: $repairException->getMessage(),
                    inputTokens: $repairResponse->usage->inputTokens,
                    outputTokens: $repairResponse->usage->outputTokens,
                    cachedTokens: $repairResponse->usage->cacheReadInputTokens,
                    costUsd: $repairCostUsd,
                    latencyMs: $repairLatencyMs,
                    related: $related,
                    projectId: $projectId,
                    scope: $scope,
                    uncalibrated: $uncalibrated,
                    promptBody: $repairPrompt,
                    responseBody: $repairResponse->text,
                    meta: ['repair_retry' => true],
                );

                $failures[] = [
                    'provider' => $step['provider'],
                    'model' => $step['model'],
                    'attempt' => $attempt,
                    'error' => $repairException,
                ];
            } catch (Throwable $e) {
                $latencyMs = $this->elapsedMs($startedAt);
                $statusCode = $this->statusCodeOf($e);

                $this->logger->record(
                    task: $task,
                    tier: $tier,
                    provider: $step['provider'],
                    model: $step['model'],
                    attempt: $attempt,
                    success: false,
                    statusCode: $statusCode,
                    errorClass: $e::class,
                    errorMessage: $e->getMessage(),
                    latencyMs: $latencyMs,
                    related: $related,
                    projectId: $projectId,
                    scope: $scope,
                    uncalibrated: $uncalibrated,
                    promptBody: $currentPrompt,
                );

                if (! $this->isFailoverable($e)) {
                    $this->budgets->settle($reservationId, $this->actualSpendSince($spendMarker, $task));
                    throw $e;
                }

                $failures[] = [
                    'provider' => $step['provider'],
                    'model' => $step['model'],
                    'attempt' => $attempt,
                    'error' => $e,
                ];
            }
        }

        $this->budgets->settle($reservationId, $this->actualSpendSince($spendMarker, $task));

        throw new TierCallFailedException($tier, $failures);
    }

    /**
     * Generate an image on the configured image tier with failover.
     *
     * @param  list<string|AiImage>  $images
     * @param  'low'|'medium'|'high'|null  $quality
     *
     * @throws TierCallFailedException|RequestException
     */
    public function generateImage(
        string $task,
        string $prompt,
        array $images = [],
        ?string $size = null,
        ?string $quality = null,
        ?int $timeout = null,
        ?Model $related = null,
        ?string $projectId = null,
        ?string $scope = null,
        string $tier = 'image',
    ): TierResponse {
        $this->budgets->assertWithinBudget($scope ?? $task, $projectId);
        $reservationId = $this->budgets->reserve($scope ?? $task, $projectId);
        $spendMarker = AiCall::query()->max('id');

        $timeoutSeconds = $timeout ?? (int) config('taste.ai.timeout_seconds', 60);
        $attachments = $this->resolveImages($images);
        $steps = $this->resolveSteps($tier, $timeoutSeconds);

        $attempt = 0;
        $failures = [];

        foreach ($steps as $step) {
            $attempt++;
            $startedAt = hrtime(true);

            try {
                $provider = Ai::fakeableImageProvider($step['alias']);
                $response = $provider->image(
                    prompt: $prompt,
                    attachments: $attachments,
                    size: $size,
                    quality: $quality,
                    model: $step['model'],
                    timeout: $timeoutSeconds,
                );

                $latencyMs = $this->elapsedMs($startedAt);
                $costUsd = AiCallLogger::extractCost($response->raw);

                $this->logger->record(
                    task: $task,
                    tier: $tier,
                    provider: $step['provider'],
                    model: $step['model'],
                    attempt: $attempt,
                    success: true,
                    statusCode: $response->raw?->status() ?? 200,
                    inputTokens: $response->usage->inputTokens,
                    outputTokens: $response->usage->outputTokens,
                    costUsd: $costUsd,
                    latencyMs: $latencyMs,
                    related: $related,
                    projectId: $projectId,
                    scope: $scope,
                    promptBody: $prompt,
                );

                $this->budgets->settle($reservationId, $this->actualSpendSince($spendMarker, $task));

                return new TierResponse(
                    tier: $tier,
                    provider: $step['provider'],
                    model: $step['model'],
                    attempt: $attempt,
                    text: '',
                    images: $response->images,
                    inputTokens: $response->usage->inputTokens,
                    outputTokens: $response->usage->outputTokens,
                    costUsd: $costUsd,
                    latencyMs: $latencyMs,
                );
            } catch (Throwable $e) {
                $latencyMs = $this->elapsedMs($startedAt);
                $statusCode = $this->statusCodeOf($e);

                $this->logger->record(
                    task: $task,
                    tier: $tier,
                    provider: $step['provider'],
                    model: $step['model'],
                    attempt: $attempt,
                    success: false,
                    statusCode: $statusCode,
                    errorClass: $e::class,
                    errorMessage: $e->getMessage(),
                    latencyMs: $latencyMs,
                    related: $related,
                    projectId: $projectId,
                    scope: $scope,
                    promptBody: $prompt,
                );

                if (! $this->isFailoverable($e)) {
                    $this->budgets->settle($reservationId, $this->actualSpendSince($spendMarker, $task));
                    throw $e;
                }

                $failures[] = [
                    'provider' => $step['provider'],
                    'model' => $step['model'],
                    'attempt' => $attempt,
                    'error' => $e,
                ];
            }
        }

        $this->budgets->settle($reservationId, $this->actualSpendSince($spendMarker, $task));

        throw new TierCallFailedException($tier, $failures);
    }

    private function actualSpendSince(mixed $spendMarker, string $task): float
    {
        try {
            $query = AiCall::query()->where('task', $task);

            if (is_string($spendMarker) && $spendMarker !== '') {
                $query->where('id', '>', $spendMarker);
            }

            return (float) $query->sum('cost_usd');
        } catch (Throwable) {
            return 0.0;
        }
    }

    /**
     * @return list<array{alias: string, provider: string, model: string}>
     */
    private function resolveSteps(string $tier, int $timeoutSeconds): array
    {
        $chain = $this->chain->chain($tier);

        if ($chain === []) {
            throw new TierCallFailedException(
                $tier,
                [],
                "No usable providers with API keys are configured for tier [{$tier}].",
            );
        }

        return $this->chain->register($chain, $timeoutSeconds);
    }

    /**
     * @param  list<string|AiImage>  $images
     * @return list<AiImage>
     */
    private function resolveImages(array $images): array
    {
        $resolved = [];

        foreach ($images as $image) {
            if ($image instanceof Base64Image) {
                if (strtolower((string) $image->mime) === 'image/webp') {
                    $pngBytes = ImageFormatConverter::convertWebpBytes($image->content());
                    $resolved[] = AiImage::fromBase64(base64_encode($pngBytes), 'image/png');
                } else {
                    $resolved[] = $image;
                }

                continue;
            }

            if ($image instanceof LocalImage) {
                $converted = ImageFormatConverter::ensureSupportedInput($image->path);
                if (str_starts_with($converted, 'data:') && preg_match('/^data:([^;]+);base64,(.+)$/s', $converted, $matches) === 1) {
                    $resolved[] = AiImage::fromBase64($matches[2], $matches[1]);
                } else {
                    $resolved[] = $image;
                }

                continue;
            }

            if ($image instanceof AiImage) {
                $resolved[] = $image;

                continue;
            }

            $normalized = ImageFormatConverter::ensureSupportedInput($image);

            if (str_starts_with($normalized, 'data:')) {
                if (preg_match('/^data:([^;]+);base64,(.+)$/s', $normalized, $matches) !== 1) {
                    throw new InvalidArgumentException('Invalid base64 image data URL.');
                }

                $resolved[] = AiImage::fromBase64($matches[2], $matches[1]);

                continue;
            }

            if (str_starts_with($normalized, 'https://') || str_starts_with($normalized, 'http://')) {
                $resolved[] = AiImage::fromUrl($normalized);

                continue;
            }

            $resolved[] = AiImage::fromPath($normalized);
        }

        return $resolved;
    }

    /**
     * @param  array<string, Type>|(Closure(JsonSchema): array<string, Type>)  $schema
     * @param  array<mixed>  $structured
     * @param  (Closure(array<string, mixed>): list<string>)|null  $validator
     * @return list<string>
     */
    private function validateStructured(array|Closure $schema, array $structured, ?Closure $validator): array
    {
        $errors = SchemaValidator::validate($schema, $structured);

        if ($errors === [] && $validator !== null) {
            /** @var array<string, mixed> $structured */
            $errors = $validator($structured);
        }

        return $errors;
    }

    /**
     * @param  list<string>  $errors
     */
    private function repairPrompt(array $errors): string
    {
        return "Your previous JSON response failed schema validation with these errors:\n- "
            .implode("\n- ", $errors)
            ."\n\nReturn only valid JSON that strictly satisfies the schema.";
    }

    private function isFailoverable(Throwable $e): bool
    {
        if ($e instanceof FailoverableException || $e instanceof ConnectionException || $e instanceof SchemaValidationException) {
            return true;
        }

        if ($e instanceof InvalidApiKeyException) {
            return false;
        }

        if ($e instanceof RequestException) {
            $status = $e->response->status();

            return $status === 402 || $status === 408 || $status === 429 || $status >= 500;
        }

        if ($e instanceof AiException) {
            return ! str_contains($e->getMessage(), '[400]') && ! str_contains($e->getMessage(), '[422]');
        }

        return false;
    }

    private function statusCodeOf(Throwable $e): ?int
    {
        if ($e instanceof RequestException) {
            return $e->response->status();
        }

        $code = $e->getCode();

        return is_int($code) && $code >= 100 && $code < 600 ? $code : null;
    }

    private function elapsedMs(int $startedAtNs): int
    {
        return (int) round((hrtime(true) - $startedAtNs) / 1_000_000);
    }
}
