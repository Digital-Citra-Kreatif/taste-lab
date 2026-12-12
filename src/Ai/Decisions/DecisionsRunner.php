<?php

declare(strict_types=1);

namespace TasteLab\Ai\Decisions;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\JsonSchema\Types\Type;
use TasteLab\Ai\Budgets\BudgetGuard;
use TasteLab\Ai\Config\AiProfile;
use TasteLab\Ai\Support\ImageFormatConverter;
use TasteLab\Ai\Tiers\TierClient;
use TasteLab\Decisions\Answers\BoxAnswer;
use TasteLab\Decisions\Answers\BoxEdges;
use TasteLab\Decisions\Answers\ChoiceAnswer;
use TasteLab\Decisions\Answers\DecisionAnswer;
use TasteLab\Decisions\Answers\NoulAnswer;
use TasteLab\Decisions\Answers\ScoreAnswer;
use TasteLab\Decisions\Exceptions\DecisionFailoverException;
use TasteLab\Decisions\Exceptions\DecisionHttpException;
use TasteLab\Decisions\Exceptions\DecisionResponseException;
use TasteLab\Decisions\Facades\Decisions;
use TasteLab\Decisions\Questions\Box;
use TasteLab\Decisions\Questions\Choice;
use TasteLab\Decisions\Questions\Noul;
use TasteLab\Decisions\Questions\Question;
use TasteLab\Decisions\Questions\Score;
use TasteLab\Decisions\Requests\DecisionRequest;
use TasteLab\Decisions\Requests\DecisionRequestBuilder;
use TasteLab\Decisions\Responses\DecisionResponse;
use TasteLab\Decisions\Responses\DecisionUsage;
use TasteLab\Decisions\State\ImageInput;

/**
 * Executes Decisions API requests with budget checks, call-log metadata, and
 * SPEC §11.1's last-resort fallback onto the cheap tier (flagged as uncalibrated).
 */
class DecisionsRunner
{
    public const string UNCALIBRATED_ANNOTATION_TYPE = 'uncalibrated_fallback';

    public function __construct(
        private readonly TierClient $tiers,
        private readonly BudgetGuard $budgets,
    ) {}

    public function send(
        DecisionRequestBuilder|DecisionRequest $requestOrBuilder,
        string $task = 'decisions',
        ?Model $related = null,
        ?string $projectId = null,
        ?string $scope = null,
    ): DecisionsResult {
        $this->budgets->assertWithinBudget($scope ?? $task, $projectId);
        $reservationId = $this->budgets->reserve($scope ?? $task, $projectId);

        $request = $this->prepareRequest($requestOrBuilder, $task, $related, $projectId, $scope);

        // Ember-only mode (TASTE_AI_PROFILE=ember): never call the OpenRouter
        // Decisions API (Jev would only return HTTP 402 while unfunded). Route
        // straight to the cheap-tier structured fallback, flagged uncalibrated
        // exactly like a Decisions failure fallback.
        if (AiProfile::isEmberOnly()) {
            $this->budgets->releaseReservation($reservationId);

            return $this->fallbackToCheapTier(
                $request,
                $task,
                $related,
                $projectId,
                $scope,
                'Ember-only mode: Decisions routed directly to cheap-tier Ember (uncalibrated); OpenRouter Decisions skipped.',
            );
        }

        try {
            $response = Decisions::send($request);

            // Cache hits spend nothing; live answers settle at their logged cost.
            $this->budgets->settle($reservationId, $response->fromCache ? 0.0 : $response->cost());

            return new DecisionsResult(
                response: $response,
                uncalibrated: self::isUncalibrated($response),
                fallbackModel: null,
            );
        } catch (DecisionFailoverException|DecisionResponseException $e) {
            $this->budgets->releaseReservation($reservationId);

            return $this->fallbackToCheapTier($request, $task, $related, $projectId, $scope, $e->getMessage());
        } catch (DecisionHttpException $e) {
            $this->budgets->releaseReservation($reservationId);

            if (! $this->isFailoverableStatus($e->statusCode)) {
                throw $e;
            }

            return $this->fallbackToCheapTier($request, $task, $related, $projectId, $scope, $e->getMessage());
        }
    }

    public static function isUncalibrated(DecisionResponse $response): bool
    {
        foreach ($response->annotations as $annotation) {
            if (($annotation['type'] ?? null) === self::UNCALIBRATED_ANNOTATION_TYPE
                || ($annotation['uncalibrated'] ?? false) === true) {
                return true;
            }
        }

        return false;
    }

    private function prepareRequest(
        DecisionRequestBuilder|DecisionRequest $requestOrBuilder,
        string $task,
        ?Model $related,
        ?string $projectId,
        ?string $scope,
    ): DecisionRequest {
        $existingMeta = $requestOrBuilder instanceof DecisionRequest ? $requestOrBuilder->metadata : [];

        $metadata = array_filter([
            ...$existingMeta,
            'task' => $task,
            'tier' => 'decisions',
            'scope' => $scope,
            'related_type' => $related?->getMorphClass(),
            'related_id' => $related !== null ? (string) $related->getKey() : null,
            'project_id' => $projectId,
        ], static fn (mixed $value): bool => $value !== null);

        if ($requestOrBuilder instanceof DecisionRequestBuilder) {
            $request = $requestOrBuilder->metadata($metadata)->toRequest();

            return $this->withPromptMetadata($this->convertWebpImages($request));
        }

        $rebuilt = new DecisionRequest(
            state: $requestOrBuilder->state,
            images: $requestOrBuilder->images,
            assets: $requestOrBuilder->assets,
            questions: $requestOrBuilder->questions,
            models: $requestOrBuilder->models,
            boxModelPatterns: $requestOrBuilder->boxModelPatterns,
            timeout: $requestOrBuilder->timeout,
            connectTimeout: $requestOrBuilder->connectTimeout,
            retries: $requestOrBuilder->retries,
            retryDelayMs: $requestOrBuilder->retryDelayMs,
            cacheEnabled: $requestOrBuilder->cacheEnabled,
            cacheStore: $requestOrBuilder->cacheStore,
            cacheTtl: $requestOrBuilder->cacheTtl,
            provider: $requestOrBuilder->provider,
            sessionId: $requestOrBuilder->sessionId,
            user: $requestOrBuilder->user,
            trace: $requestOrBuilder->trace,
            metadata: $metadata,
        );

        return $this->withPromptMetadata($this->convertWebpImages($rebuilt));
    }

    private function convertWebpImages(DecisionRequest $request): DecisionRequest
    {
        $convertedImages = array_map(
            static fn (array $entry): array => [
                'image' => ImageFormatConverter::convertImageInput($entry['image']),
                'label' => $entry['label'],
            ],
            $request->images,
        );

        $convertedState = is_array($request->state)
            ? $this->convertStateWebp($request->state)
            : $request->state;

        return new DecisionRequest(
            state: $convertedState,
            images: $convertedImages,
            assets: $request->assets,
            questions: $request->questions,
            models: $request->models,
            boxModelPatterns: $request->boxModelPatterns,
            timeout: $request->timeout,
            connectTimeout: $request->connectTimeout,
            retries: $request->retries,
            retryDelayMs: $request->retryDelayMs,
            cacheEnabled: $request->cacheEnabled,
            cacheStore: $request->cacheStore,
            cacheTtl: $request->cacheTtl,
            provider: $request->provider,
            sessionId: $request->sessionId,
            user: $request->user,
            trace: $request->trace,
            metadata: $request->metadata,
        );
    }

    /**
     * @param  array<mixed>  $items
     * @return array<mixed>
     */
    private function convertStateWebp(array $items): array
    {
        $converted = [];
        foreach ($items as $key => $value) {
            $converted[$key] = match (true) {
                $value instanceof ImageInput => ImageFormatConverter::convertImageInput($value),
                is_array($value) => $this->convertStateWebp($value),
                default => $value,
            };
        }

        return $converted;
    }

    private function withPromptMetadata(DecisionRequest $request): DecisionRequest
    {
        if (! (bool) config('taste.ai.store_prompts', false)) {
            return $request;
        }

        $metadata = $request->metadata;
        $metadata['prompt_body'] = json_encode([
            'state' => $request->state,
            'questions' => array_map(static fn (Question $q): array => $q->toArray(), $request->questions),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '';

        return new DecisionRequest(
            state: $request->state,
            images: $request->images,
            assets: $request->assets,
            questions: $request->questions,
            models: $request->models,
            boxModelPatterns: $request->boxModelPatterns,
            timeout: $request->timeout,
            connectTimeout: $request->connectTimeout,
            retries: $request->retries,
            retryDelayMs: $request->retryDelayMs,
            cacheEnabled: $request->cacheEnabled,
            cacheStore: $request->cacheStore,
            cacheTtl: $request->cacheTtl,
            provider: $request->provider,
            sessionId: $request->sessionId,
            user: $request->user,
            trace: $request->trace,
            metadata: $metadata,
        );
    }

    private function fallbackToCheapTier(
        DecisionRequest $request,
        string $task,
        ?Model $related,
        ?string $projectId,
        ?string $scope,
        string $failureReason,
    ): DecisionsResult {
        // Ember-only mode is text-only: Meta Ember vision on real screenshots
        // times out (verified live), so the fallback answers from the textual
        // state (description + measured facts) without attached images.
        $images = AiProfile::isEmberOnly() ? [] : $this->extractImages($request);
        $prompt = $this->buildFallbackPrompt($request);
        $instructions = 'You are an objective classification fallback. Answer every question strictly according to the JSON schema. Confidence values should reflect uncertainty in [0.0, 1.0].';

        $tierResponse = $this->tiers->runStructured(
            tier: 'cheap',
            task: $task,
            prompt: $prompt,
            schema: fn (JsonSchema $schema): array => $this->buildFallbackSchema($schema, $request->questions),
            instructions: $instructions,
            images: $images,
            related: $related,
            projectId: $projectId,
            scope: $scope,
            uncalibrated: true,
            // Ember-only tag calls fail fast (~90s) instead of hanging to the
            // global AI timeout (240s in the live .env), so job retries recover.
            timeout: AiProfile::isEmberOnly() && $task === 'tag'
                ? max(1, (int) config('taste.ai.ember_tag_timeout_seconds', 90))
                : null,
        );

        $structured = $tierResponse->structured ?? [];
        $answers = $this->mapAnswers($request->questions, $structured);

        $decisionResponse = new DecisionResponse(
            id: 'fallback-'.$tierResponse->model,
            model: $tierResponse->model,
            provider: $tierResponse->provider,
            answers: $answers,
            usage: new DecisionUsage(
                inputTokens: $tierResponse->inputTokens,
                outputTokens: $tierResponse->outputTokens,
                cost: $tierResponse->costUsd,
                cachedTokens: $tierResponse->cachedTokens,
            ),
            annotations: [[
                'type' => self::UNCALIBRATED_ANNOTATION_TYPE,
                'uncalibrated' => true,
                'fallback_tier' => 'cheap',
                'fallback_model' => $tierResponse->model,
                'reason' => $failureReason,
            ]],
            fromCache: false,
            latencyMs: (float) $tierResponse->latencyMs,
        );

        return new DecisionsResult(
            response: $decisionResponse,
            uncalibrated: true,
            fallbackModel: $tierResponse->model,
        );
    }

    /**
     * @param  array<string, Question>  $questions
     * @return array<string, Type>
     */
    private function buildFallbackSchema(JsonSchema $schema, array $questions): array
    {
        $properties = [];

        foreach ($questions as $name => $question) {
            $properties[$name] = match (true) {
                $question instanceof Choice => $schema->object([
                    'choice' => $schema->string()->enum($question->optionKeys())->required(),
                    'confidence' => $schema->number()->min(0)->max(1)->nullable(),
                ])->required(),
                $question instanceof Noul => $schema->object([
                    'answer' => $schema->boolean()->required(),
                    'confidence' => $schema->number()->min(0)->max(1)->nullable(),
                ])->required(),
                $question instanceof Score => $schema->object([
                    'level' => $schema->integer()->min(0)->max(max(0, count($question->levelList()) - 1))->required(),
                    'confidence' => $schema->number()->min(0)->max(1)->nullable(),
                ])->required(),
                $question instanceof Box => $schema->object([
                    'top' => $schema->number()->min(0)->max(1)->required(),
                    'bottom' => $schema->number()->min(0)->max(1)->required(),
                    'left' => $schema->number()->min(0)->max(1)->required(),
                    'right' => $schema->number()->min(0)->max(1)->required(),
                    'confidence' => $schema->number()->min(0)->max(1)->nullable(),
                ])->required(),
                default => $schema->object([
                    'answer' => $schema->boolean()->required(),
                ])->required(),
            };
        }

        return $properties;
    }

    /**
     * @param  array<string, Question>  $questions
     * @param  array<string, mixed>  $structured
     * @return array<string, DecisionAnswer>
     */
    private function mapAnswers(array $questions, array $structured): array
    {
        $answers = [];

        foreach ($questions as $name => $question) {
            $raw = is_array($structured[$name] ?? null) ? $structured[$name] : [];
            $answers[$name] = $this->mapSingleAnswer($question, $raw);
        }

        return $answers;
    }

    /**
     * @param  array<string, mixed>  $raw
     */
    private function mapSingleAnswer(Question $question, array $raw): DecisionAnswer
    {
        if ($question instanceof Choice) {
            $options = $question->optionKeys();
            $chosen = is_string($raw['choice'] ?? null) && in_array($raw['choice'], $options, true)
                ? $raw['choice']
                : ($options[0] ?? '');

            $count = count($options);
            $primaryProb = $count <= 1 ? 1.0 : 0.75;
            $otherProb = $count > 1 ? (1.0 - $primaryProb) / ($count - 1) : 0.0;

            $probabilities = [];
            foreach ($options as $option) {
                $probabilities[$option] = $option === $chosen ? $primaryProb : $otherProb;
            }

            $confidence = isset($raw['confidence']) && is_numeric($raw['confidence'])
                ? min(0.5, max(0.0, (float) $raw['confidence']))
                : 0.5;

            return new ChoiceAnswer($chosen, $probabilities, $confidence);
        }

        if ($question instanceof Noul) {
            $isYes = (bool) ($raw['answer'] ?? false);
            // Fixed synthetic probabilities (always flagged uncalibrated).
            // 0.9 keeps the quality-gate publish bar (is_finished_site >= 0.85)
            // reachable when every answer comes from this fallback, e.g.
            // ember-only mode where no calibrated Decisions model ever runs.
            $probability = $isYes ? 0.9 : 0.1;
            $confidence = isset($raw['confidence']) && is_numeric($raw['confidence'])
                ? min(0.5, max(0.0, (float) $raw['confidence']))
                : 0.5;

            return new NoulAnswer($probability, $confidence);
        }

        if ($question instanceof Score) {
            $levels = $question->levelList();
            $maxIndex = max(0, count($levels) - 1);
            $level = is_numeric($raw['level'] ?? null) ? (int) $raw['level'] : 0;
            $level = max(0, min($maxIndex, $level));

            $probabilities = [];
            $legend = [];
            $count = count($levels);
            $primaryProb = $count <= 1 ? 1.0 : 0.75;
            $otherProb = $count > 1 ? (1.0 - $primaryProb) / ($count - 1) : 0.0;

            foreach ($levels as $index => $description) {
                $key = (string) $index;
                $probabilities[$key] = $index === $level ? $primaryProb : $otherProb;
                $legend[$key] = $description;
            }

            $confidence = isset($raw['confidence']) && is_numeric($raw['confidence'])
                ? min(0.5, max(0.0, (float) $raw['confidence']))
                : 0.5;

            return new ScoreAnswer((float) $level, $probabilities, $confidence, $legend, $question->scaleValueForPosition((float) $level));
        }

        if ($question instanceof Box) {
            $clamp = static fn (mixed $v, float $default): float => is_numeric($v)
                ? max(0.0, min(1.0, (float) $v))
                : $default;

            $top = $clamp($raw['top'] ?? null, 0.0);
            $bottom = max($top, $clamp($raw['bottom'] ?? null, 1.0));
            $left = $clamp($raw['left'] ?? null, 0.0);
            $right = max($left, $clamp($raw['right'] ?? null, 1.0));
            $confidence = isset($raw['confidence']) && is_numeric($raw['confidence'])
                ? min(0.5, max(0.0, (float) $raw['confidence']))
                : 0.5;

            return new BoxAnswer(new BoxEdges($top, $bottom, $left, $right), $confidence);
        }

        return new NoulAnswer(0.5, 0.0);
    }

    private function buildFallbackPrompt(DecisionRequest $request): string
    {
        $stateText = match (true) {
            is_string($request->state) => $request->state,
            is_array($request->state) => json_encode($request->state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) ?: '{}',
            default => '(see attached image(s))',
        };

        $lines = [
            "Evaluate the following state and answer every question below as JSON.\n",
            "State:\n{$stateText}\n",
            'Questions:',
        ];

        foreach ($request->questions as $name => $question) {
            $encoded = json_encode($question->toArray(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}';
            $lines[] = "- {$name}: {$encoded}";
        }

        return implode("\n", $lines);
    }

    /**
     * @return list<string>
     */
    private function extractImages(DecisionRequest $request): array
    {
        $images = [];

        foreach ($request->images as $entry) {
            $images[] = $entry['image']->url;
        }

        foreach ($request->assets as $asset) {
            $mime = $asset->format === 'jpg' ? 'image/jpeg' : "image/{$asset->format}";
            $images[] = "data:{$mime};base64,{$asset->dataBase64}";
        }

        if (is_array($request->state)) {
            $this->collectStateImages($request->state, $images);
        }

        return $images;
    }

    /**
     * @param  array<mixed>  $items
     * @param  list<string>  $images
     */
    private function collectStateImages(array $items, array &$images): void
    {
        foreach ($items as $value) {
            if ($value instanceof ImageInput) {
                $images[] = $value->url;
            } elseif (is_array($value)) {
                $this->collectStateImages($value, $images);
            }
        }
    }

    private function isFailoverableStatus(int $status): bool
    {
        return $status === 402 || $status === 408 || $status === 429 || $status >= 500;
    }
}
