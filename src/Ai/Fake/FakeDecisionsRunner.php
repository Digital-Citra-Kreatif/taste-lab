<?php

declare(strict_types=1);

namespace TasteLab\Ai\Fake;

use Illuminate\Database\Eloquent\Model;
use TasteLab\Ai\Decisions\DecisionsResult;
use TasteLab\Ai\Decisions\DecisionsRunner;
use TasteLab\Ai\Logging\AiCallLogger;
use TasteLab\Decisions\Answers\BoxAnswer;
use TasteLab\Decisions\Answers\BoxEdges;
use TasteLab\Decisions\Answers\ChoiceAnswer;
use TasteLab\Decisions\Answers\NoulAnswer;
use TasteLab\Decisions\Answers\ScoreAnswer;
use TasteLab\Decisions\Questions\Box;
use TasteLab\Decisions\Questions\Choice;
use TasteLab\Decisions\Questions\Noul;
use TasteLab\Decisions\Questions\Score;
use TasteLab\Decisions\Requests\DecisionRequest;
use TasteLab\Decisions\Requests\DecisionRequestBuilder;
use TasteLab\Decisions\Responses\DecisionResponse;
use TasteLab\Decisions\Responses\DecisionUsage;

/**
 * Deterministic offline Decisions runner (TASTE_FAKE_AI demo mode).
 *
 * Answers are derived from a hash of the request state, image inputs and
 * question name, so the same prompt always gets the same answer and
 * different designs get different (but stable) tags. Cross-question
 * coherence is kept for coupled questions used by the app: the
 * `visual_style` choice and its per-style Nouls agree, comment group
 * choices react to comment keywords, and the clone-check / quality-gate
 * questions return plausible passing values.
 */
class FakeDecisionsRunner extends DecisionsRunner
{
    /** @var array<string, list<string>> */
    private const array GROUP_KEYWORDS = [
        'type' => ['serif', 'sans', 'type', 'font', 'headline', 'typography', 'mono'],
        'typography' => ['serif', 'sans', 'type', 'font', 'headline', 'typography', 'mono'],
        'colour' => ['colour', 'color', 'dark', 'light', 'palette', 'warm', 'cool', 'contrast'],
        'color' => ['colour', 'color', 'dark', 'light', 'palette', 'warm', 'cool', 'contrast'],
        'layout' => ['layout', 'grid', 'composition', 'split', 'asymmetric', 'column'],
        'spacing' => ['spacing', 'airy', 'whitespace', 'roomy', 'crowded', 'busy', 'dense', 'breathing'],
        'mood' => ['mood', 'calm', 'bold', 'feel', 'feels', 'tone'],
        'imagery' => ['image', 'photo', 'photograph', 'illustration', 'imagery', 'video'],
        'detail' => ['detail', 'ornament', 'border', 'shadow', 'gradient', 'icon', 'grain'],
        'style' => ['style', 'minimal', 'editorial', 'brutalist', 'luxury', 'playful'],
        'shape' => ['shape', 'corner', 'rounded', 'sharp', 'radius'],
        'imagery ' => ['image'],
    ];

    public function __construct(
        private readonly ?AiCallLogger $logger = null,
    ) {
        // Intentionally does not call the parent constructor.
    }

    public function send(
        DecisionRequestBuilder|DecisionRequest $requestOrBuilder,
        string $task = 'decisions',
        ?Model $related = null,
        ?string $projectId = null,
        ?string $scope = null,
    ): DecisionsResult {
        $request = $requestOrBuilder instanceof DecisionRequestBuilder
            ? $requestOrBuilder->toRequest()
            : $requestOrBuilder;

        $startedAt = hrtime(true);
        $seedBase = $this->seedBase($request, $related);
        $comment = $this->extractComment($request);
        $chosenStyle = $this->chosenVisualStyle($request, $seedBase);

        $answers = [];
        foreach ($request->questions as $name => $question) {
            $answers[$name] = $this->answerFor($name, $question, $seedBase, $comment, $chosenStyle);
        }

        $response = new DecisionResponse(
            id: 'fake-'.substr(hash('sha256', $seedBase), 0, 12),
            model: 'fake-decisions',
            provider: 'fake',
            answers: $answers,
            usage: new DecisionUsage(inputTokens: 0, outputTokens: 0, cost: 0.0),
            annotations: [['type' => 'fake_ai', 'fake' => true]],
            fromCache: false,
            latencyMs: (float) max(1, (int) round((hrtime(true) - $startedAt) / 1_000_000)),
        );

        if ($this->logger !== null) {
            $this->logger->record(
                task: $task,
                tier: 'decisions',
                provider: 'fake',
                model: 'fake-decisions',
                attempt: 1,
                success: true,
                statusCode: 200,
                costUsd: 0.0,
                latencyMs: (int) $response->latencyMs,
                related: $related,
                projectId: $projectId,
                scope: $scope,
                meta: ['fake_ai' => true],
            );
        }

        return new DecisionsResult(response: $response, uncalibrated: false, fallbackModel: null);
    }

    private function seedBase(DecisionRequest $request, ?Model $related): string
    {
        $state = $request->state;

        $stateText = is_string($state)
            ? $state
            : (is_array($state) ? (string) json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : '');

        $imageSeeds = [];
        foreach ($request->images as $entry) {
            $imageSeeds[] = $entry['image']->url;
        }

        $relatedSeed = $related !== null
            ? $related->getMorphClass().':'.(string) $related->getKey()
            : '';

        return hash('sha256', $stateText.'|'.implode('|', $imageSeeds).'|'.$relatedSeed);
    }

    private function extractComment(DecisionRequest $request): ?string
    {
        if (is_array($request->state) && is_string($request->state['comment'] ?? null)) {
            return $request->state['comment'];
        }

        return null;
    }

    private function chosenVisualStyle(DecisionRequest $request, string $seedBase): ?string
    {
        $question = $request->questions['visual_style'] ?? null;

        if (! $question instanceof Choice) {
            return null;
        }

        $options = $question->optionKeys();

        if ($options === []) {
            return null;
        }

        return $options[$this->hashIndex($seedBase.':visual_style') % count($options)];
    }

    private function answerFor(string $name, mixed $question, string $seedBase, ?string $comment, ?string $chosenStyle): mixed
    {
        if ($question instanceof Choice) {
            return $this->choiceAnswer($name, $question, $seedBase, $comment);
        }

        if ($question instanceof Score) {
            return $this->scoreAnswer($name, $question, $seedBase);
        }

        if ($question instanceof Box) {
            $top = 0.05 + ($this->rand01($seedBase.':'.$name.':top') * 0.15);
            $left = 0.05 + ($this->rand01($seedBase.':'.$name.':left') * 0.15);

            return new BoxAnswer(
                new BoxEdges($top, $top + 0.3, $left, $left + 0.4),
                0.6,
            );
        }

        if ($question instanceof Noul) {
            return new NoulAnswer($this->noulProbability($name, $seedBase, $comment, $chosenStyle), 0.7);
        }

        return new NoulAnswer(0.5, 0.0);
    }

    private function choiceAnswer(string $name, Choice $question, string $seedBase, ?string $comment): ChoiceAnswer
    {
        $options = $question->optionKeys();

        if ($options === []) {
            return new ChoiceAnswer('', [], 0.0);
        }

        if (str_starts_with($name, 'group_') && $comment !== null) {
            return $this->commentChoice($name, $options, $comment);
        }

        if ($options === ['praises', 'criticizes', 'not_mentioned'] && $comment !== null) {
            return $this->commentChoice($name, $options, $comment);
        }

        $index = $this->hashIndex($seedBase.':'.$name) % count($options);
        $chosen = $options[$index];
        $peak = 0.74 + ($this->rand01($seedBase.':'.$name.':peak') * 0.12);
        $rest = (1.0 - $peak) / max(1, count($options) - 1);

        $probabilities = [];
        foreach ($options as $option) {
            $probabilities[$option] = $option === $chosen ? round($peak, 4) : round($rest, 4);
        }

        return new ChoiceAnswer($chosen, $probabilities, round($peak, 4));
    }

    /**
     * @param  list<string>  $options
     */
    private function commentChoice(string $name, array $options, string $comment): ChoiceAnswer
    {
        $group = strtolower(str_replace('_', ' ', preg_replace('/^group_/', '', $name) ?? $name));
        $lower = strtolower($comment);
        $keywords = self::GROUP_KEYWORDS[$group] ?? [$group];

        $matched = false;
        foreach ($keywords as $keyword) {
            if (str_contains($lower, $keyword)) {
                $matched = true;

                break;
            }
        }

        $negative = (bool) preg_match('/\b(too|hate|dislike|avoid|busy|crowded|noisy|messy)\b/', $lower);

        $probabilities = array_fill_keys($options, 0.1);

        if (! $matched) {
            $choice = 'not_mentioned';
            $probabilities = ['praises' => 0.1, 'criticizes' => 0.1, 'not_mentioned' => 0.8];
        } elseif ($negative) {
            $choice = 'criticizes';
            $probabilities = ['praises' => 0.12, 'criticizes' => 0.78, 'not_mentioned' => 0.1];
        } else {
            $choice = 'praises';
            $probabilities = ['praises' => 0.82, 'criticizes' => 0.08, 'not_mentioned' => 0.1];
        }

        if (! in_array($choice, $options, true)) {
            $choice = $options[0];
        }

        $filtered = [];
        foreach ($options as $option) {
            $filtered[$option] = $probabilities[$option] ?? 0.1;
        }

        return new ChoiceAnswer($choice, $filtered, $filtered[$choice] ?? 0.5);
    }

    private function scoreAnswer(string $name, Score $question, string $seedBase): ScoreAnswer
    {
        $levels = $question->levelList();
        $count = count($levels);

        if ($count === 0) {
            return new ScoreAnswer(0.0, ['0' => 1.0], 0.5, []);
        }

        $chosenIndex = $name === 'layout_similarity' && $count > 1
            ? 1
            : $this->hashIndex($seedBase.':'.$name) % $count;

        $probabilities = [];
        $legend = [];
        $rest = $count > 1 ? 0.38 / ($count - 1) : 0.0;

        foreach ($levels as $index => $description) {
            $key = (string) $index;

            if ($index === $chosenIndex) {
                $prob = 0.62;
            } elseif (abs($index - $chosenIndex) === 1) {
                $prob = 0.14;
            } else {
                $prob = $rest / 2;
            }

            $probabilities[$key] = round($prob, 4);
            $legend[$key] = $description;
        }

        // Renormalize so probabilities sum to ~1.
        $sum = array_sum($probabilities);
        if ($sum > 0.0) {
            foreach ($probabilities as $key => $prob) {
                $probabilities[$key] = round($prob / $sum, 4);
            }
        }

        return new ScoreAnswer((float) $chosenIndex, $probabilities, 0.62, $legend);
    }

    private function noulProbability(string $name, string $seedBase, ?string $comment, ?string $chosenStyle): float
    {
        return match ($name) {
            'is_finished_site' => 0.96,
            'obstructed' => 0.06,
            'is_high_quality' => 0.88,
            'is_near_copy' => 0.07,
            'is_actionable_feedback' => $comment !== null && trim($comment) !== '' ? 0.9 : 0.25,
            default => $this->defaultNoul($name, $seedBase, $chosenStyle),
        };
    }

    private function defaultNoul(string $name, string $seedBase, ?string $chosenStyle): float
    {
        if (str_starts_with($name, 'visual_style_is_') && $chosenStyle !== null) {
            $option = substr($name, strlen('visual_style_is_'));

            return $option === $chosenStyle
                ? round(0.84 + ($this->rand01($seedBase.':'.$name) * 0.08), 4)
                : round(0.05 + ($this->rand01($seedBase.':'.$name) * 0.15), 4);
        }

        return round(0.06 + ($this->rand01($seedBase.':'.$name) * 0.88), 4);
    }

    private function hashIndex(string $seed): int
    {
        return (int) substr(hash('sha256', $seed), 0, 8);
    }

    private function rand01(string $seed): float
    {
        return ((int) substr(hash('sha256', $seed), 0, 8) % 10000) / 10000.0;
    }
}
