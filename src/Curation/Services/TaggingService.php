<?php

declare(strict_types=1);

namespace TasteLab\Curation\Services;

use App\Enums\Taste\AttributeKind;
use App\Enums\Taste\AttributeSource;
use App\Models\Taste\Design;
use App\Models\Taste\DesignAttribute;
use App\Models\Taste\DesignCapture;
use App\Models\Taste\TaxonomyAttribute;
use Illuminate\Support\Collection;
use TasteLab\Ai\Config\AiProfile;
use TasteLab\Ai\Decisions\DecisionsResult;
use TasteLab\Ai\Decisions\DecisionsRunner;
use TasteLab\Ai\Models\AiCall;
use TasteLab\Curation\Exceptions\CurationException;
use TasteLab\Decisions\Answers\ChoiceAnswer;
use TasteLab\Decisions\Answers\NoulAnswer;
use TasteLab\Decisions\Answers\ScoreAnswer;
use TasteLab\Decisions\Exceptions\DecisionHttpException;
use TasteLab\Decisions\Exceptions\DecisionValidationException;
use TasteLab\Decisions\Facades\Decisions;
use TasteLab\Decisions\Questions\Choice;
use TasteLab\Decisions\Questions\Noul;
use TasteLab\Decisions\Questions\Question;
use TasteLab\Decisions\Questions\Score;

/**
 * Tags designs against the current (or target) taxonomy via OpenRouter Decisions API
 * with probability distributions, per-style Noul disambiguation, chunking, and
 * incremental taxonomy-change re-tagging (SPEC §6.3, §6.6, §11.5).
 */
final class TaggingService
{
    public function __construct(
        private readonly DecisionsRunner $decisions,
    ) {}

    /**
     * @param  list<string>|null  $onlyAttributeKeys
     * @return Collection<int, DesignAttribute>
     */
    public function tag(
        Design $design,
        ?DesignCapture $capture = null,
        ?int $taxonomyVersion = null,
        ?array $onlyAttributeKeys = null,
    ): Collection {
        $capture ??= $design->currentCapture;
        if (! $capture instanceof DesignCapture) {
            throw new CurationException("Design [{$design->id}] has no capture to tag.");
        }

        $version = $taxonomyVersion ?? self::currentTaxonomyVersion();

        $query = TaxonomyAttribute::query()
            ->forVersion($version)
            ->where('kind', '!=', AttributeKind::Measured->value)
            ->ordered();

        if ($onlyAttributeKeys !== null && $onlyAttributeKeys !== []) {
            $query->whereIn('key', $onlyAttributeKeys);
        }

        /** @var Collection<int, TaxonomyAttribute> $attributes */
        $attributes = $query->get();

        if ($attributes->isEmpty()) {
            return new Collection;
        }

        $questions = [];
        /** @var array<string, TaxonomyAttribute> $attrByKey */
        $attrByKey = [];
        $styleNoulKeys = [];

        foreach ($attributes as $attribute) {
            $question = $this->toQuestion($attribute);
            if ($question === null) {
                continue;
            }

            $questions[$attribute->key] = $question;
            $attrByKey[$attribute->key] = $attribute;

            if ($attribute->key === 'visual_style' && (bool) config('taste.curation.per_style_noul', true)) {
                foreach ($this->buildPerStyleNoulQuestions($attribute) as $noulKey => $noulQuestion) {
                    $questions[$noulKey] = $noulQuestion['question'];
                    $styleNoulKeys[$noulKey] = $noulQuestion['option'];
                }
            }
        }

        $foldPath = CaptureService::resolveFoldPngPath($capture);
        if ($foldPath === null || ! is_file($foldPath)) {
            throw new CurationException("Fold screenshot missing for design [{$design->id}] capture [{$capture->id}].");
        }

        $stateText = $this->buildStateText($design, $capture, $version);
        $answers = [];
        $modelUsed = (string) config('taste.decisions.model', 'typesafe/jev-1.14');

        try {
            $result = $this->sendBatch($design, $stateText, $foldPath, $questions);
            $answers = $result->response->answers;
            $modelUsed = $result->response->model;
        } catch (DecisionHttpException|DecisionValidationException $e) {
            // Split into chunks only if payload/question count exceeded API limits (400/413/422)
            if ($e instanceof DecisionHttpException && ! in_array($e->statusCode, [400, 413, 422], true)) {
                throw $e;
            }

            $chunkSize = max(1, (int) config('taste.curation.decisions_chunk_size', 15));
            foreach (array_chunk($questions, $chunkSize, true) as $chunk) {
                $chunkResult = $this->sendBatch($design, $stateText, $foldPath, $chunk);
                foreach ($chunkResult->response->answers as $k => $v) {
                    $answers[$k] = $v;
                }
                $modelUsed = $chunkResult->response->model;
            }
        }

        // Capture per-style Noul probabilities for disambiguation & inspection
        $styleNoulProbs = [];
        foreach ($styleNoulKeys as $noulKey => $optionKey) {
            $noulAnswer = $answers[$noulKey] ?? null;
            if ($noulAnswer instanceof NoulAnswer) {
                $styleNoulProbs[$optionKey] = round($noulAnswer->probability, 4);
            }
        }

        if ($styleNoulProbs !== []) {
            $measured = is_array($capture->measured) ? $capture->measured : [];
            $measured['visual_style_noul'] = $styleNoulProbs;
            $capture->forceFill(['measured' => $measured])->save();
        }

        $saved = new Collection;

        foreach ($attrByKey as $key => $attribute) {
            $answer = $answers[$key] ?? null;
            if ($answer === null) {
                continue;
            }

            $payload = $this->mapAnswer($attribute, $answer, $styleNoulProbs);
            if ($payload === null) {
                continue;
            }

            $record = DesignAttribute::query()->updateOrCreate(
                [
                    'design_id' => $design->id,
                    'attribute_key' => $attribute->key,
                    'taxonomy_version' => $version,
                    'source' => AttributeSource::Ai->value,
                ],
                [
                    'capture_id' => $capture->id,
                    'distribution' => $payload['distribution'],
                    'value' => $payload['value'],
                    'confidence' => $payload['confidence'],
                    'model' => $modelUsed,
                ],
            );

            if ($attribute->key === 'industry') {
                $design->forceFill(['industry' => $payload['value']])->save();
            }

            $saved->push($record);
        }

        return $saved;
    }

    public static function currentTaxonomyVersion(): int
    {
        return (int) (TaxonomyAttribute::query()->max('version') ?? 1);
    }

    /**
     * Determine which non-measured attribute keys were added or modified between two taxonomy versions.
     *
     * @return list<string>
     */
    public function affectedAttributes(int $fromVersion, int $toVersion): array
    {
        $oldByKey = TaxonomyAttribute::query()
            ->forVersion($fromVersion)
            ->where('kind', '!=', AttributeKind::Measured->value)
            ->get()
            ->keyBy('key');

        $newAttrs = TaxonomyAttribute::query()
            ->forVersion($toVersion)
            ->where('kind', '!=', AttributeKind::Measured->value)
            ->ordered()
            ->get();

        $affected = [];

        foreach ($newAttrs as $attr) {
            /** @var TaxonomyAttribute|null $old */
            $old = $oldByKey->get($attr->key);
            if ($old === null) {
                $affected[] = $attr->key;

                continue;
            }

            if ($old->kind !== $attr->kind
                || $old->options !== $attr->options
                || $old->scale !== $attr->scale
                || $old->jev_instructions !== $attr->jev_instructions
                || $old->jev_criteria !== $attr->jev_criteria) {
                $affected[] = $attr->key;
            }
        }

        return $affected;
    }

    /**
     * Copy unchanged attributes from $fromVersion to $toVersion for a design without calling the AI API.
     *
     * @param  list<string>  $affectedKeys
     */
    public function carryForwardUnchanged(Design $design, int $fromVersion, int $toVersion, array $affectedKeys): int
    {
        if ($fromVersion === $toVersion) {
            return 0;
        }

        $targetKeys = TaxonomyAttribute::query()
            ->forVersion($toVersion)
            ->where('kind', '!=', AttributeKind::Measured->value)
            ->pluck('key')
            ->all();

        $unchangedKeys = array_values(array_diff($targetKeys, $affectedKeys));
        if ($unchangedKeys === []) {
            return 0;
        }

        $copied = 0;
        $existingOld = DesignAttribute::query()
            ->where('design_id', $design->id)
            ->where('taxonomy_version', $fromVersion)
            ->whereIn('attribute_key', $unchangedKeys)
            ->get();

        foreach ($existingOld as $oldRow) {
            DesignAttribute::query()->updateOrCreate(
                [
                    'design_id' => $design->id,
                    'attribute_key' => $oldRow->attribute_key,
                    'taxonomy_version' => $toVersion,
                    'source' => $oldRow->source->value,
                ],
                [
                    'capture_id' => $oldRow->capture_id,
                    'distribution' => $oldRow->distribution,
                    'value' => $oldRow->value,
                    'confidence' => $oldRow->confidence,
                    'model' => $oldRow->model,
                ],
            );
            $copied++;
        }

        return $copied;
    }

    /**
     * @param  array<string, Question>  $questions
     */
    private function sendBatch(
        Design $design,
        string $stateText,
        string $foldPath,
        array $questions,
    ): DecisionsResult {
        $builder = Decisions::state($stateText)
            ->imageFromPath($foldPath)
            ->questions($questions);

        return $this->decisions->send(
            $builder,
            task: 'tag',
            related: $design,
            scope: AiCall::SCOPE_CURATION,
        );
    }

    private function buildStateText(Design $design, ?DesignCapture $capture, int $taxonomyVersion): string
    {
        $lines = [
            "Website above-the-fold screenshot (1440x900). Taxonomy version: v{$taxonomyVersion}.",
            'Classify every visual, typographic, colour, layout, ornament, mood, and industry attribute objectively.',
        ];

        if (is_string($design->headline_summary) && trim($design->headline_summary) !== '') {
            $lines[] = 'Summary: '.trim($design->headline_summary);
        }

        if (is_string($design->description) && trim($design->description) !== '') {
            $lines[] = 'Full-page description: '.trim($design->description);
        }

        // Ember-only (text-only) fallback: no screenshot is attached, so carry
        // the measured facts in the state text for the model to judge from.
        if (AiProfile::isEmberOnly() && $capture instanceof DesignCapture) {
            $lines[] = MeasurementService::factsSummary($capture);
        }

        return implode("\n\n", $lines);
    }

    private function toQuestion(TaxonomyAttribute $attribute): ?Question
    {
        $instructions = $attribute->jev_instructions ?: $attribute->label;
        $criteria = is_array($attribute->jev_criteria) ? $attribute->jev_criteria : [];

        return match ($attribute->kind) {
            AttributeKind::Choice => Choice::make(
                $instructions,
                array_keys($attribute->options ?? []),
                $criteria,
            ),
            AttributeKind::Score => $this->buildScoreQuestion($attribute, $instructions, $criteria),
            AttributeKind::Tag => Noul::make(
                $instructions,
                $criteria['yes'] ?? null,
                $criteria['no'] ?? null,
            ),
            AttributeKind::Measured => null,
        };
    }

    /**
     * @param  array<string, string>  $criteria
     */
    private function buildScoreQuestion(TaxonomyAttribute $attribute, string $instructions, array $criteria): Score
    {
        if ($criteria !== []) {
            ksort($criteria, SORT_NUMERIC);

            return Score::make($instructions, array_values($criteria));
        }

        $labels = is_array($attribute->scale['labels'] ?? null) ? $attribute->scale['labels'] : ['1', '2', '3', '4', '5'];
        ksort($labels, SORT_NUMERIC);

        return Score::make($instructions, array_values(array_map('strval', $labels)));
    }

    /**
     * Per-style Noul questions sent alongside the visual_style Choice question (bake-off finding).
     *
     * @return array<string, array{option: string, question: Noul}>
     */
    private function buildPerStyleNoulQuestions(TaxonomyAttribute $visualStyle): array
    {
        $options = is_array($visualStyle->options) ? $visualStyle->options : [];
        $criteria = is_array($visualStyle->jev_criteria) ? $visualStyle->jev_criteria : [];
        $questions = [];

        foreach ($options as $optionKey => $label) {
            $criterion = $criteria[$optionKey] ?? $label;
            $questions["visual_style_is_{$optionKey}"] = [
                'option' => $optionKey,
                'question' => Noul::make(
                    "Does this website clearly exhibit the '{$label}' visual style? ({$criterion})",
                    "Yes, '{$label}' cues strongly describe this page.",
                    "No, '{$label}' does not characterize this page.",
                ),
            ];
        }

        return $questions;
    }

    /**
     * @param  array<string, float>  $styleNoulProbs
     * @return array{distribution: array<int|string, float>, value: string, confidence: float}|null
     */
    private function mapAnswer(TaxonomyAttribute $attribute, mixed $answer, array $styleNoulProbs): ?array
    {
        if ($attribute->kind === AttributeKind::Choice && $answer instanceof ChoiceAnswer) {
            $probabilities = $answer->probabilities;
            $choice = $answer->choice;
            $confidence = $answer->confidence > 0.0
                ? $answer->confidence
                : (float) ($probabilities !== [] ? max($probabilities) : 0.0);

            // Bake-off disambiguation: if Choice picked 'minimal' with weak margin while a specific
            // non-minimal style has strong Noul support, promote the specific style.
            if ($attribute->key === 'visual_style' && $choice === 'minimal' && $styleNoulProbs !== []) {
                $threshold = (float) config('taste.curation.per_style_noul_override_threshold', 0.65);
                $minimalNoul = $styleNoulProbs['minimal'] ?? 0.5;
                $bestSpecific = null;
                $bestSpecificProb = 0.0;

                foreach ($styleNoulProbs as $opt => $prob) {
                    if ($opt !== 'minimal' && $prob > $bestSpecificProb) {
                        $bestSpecificProb = $prob;
                        $bestSpecific = $opt;
                    }
                }

                if ($bestSpecific !== null
                    && $confidence < 0.60
                    && $bestSpecificProb >= $threshold
                    && $bestSpecificProb >= $minimalNoul + 0.15) {
                    $choice = $bestSpecific;
                    $confidence = $bestSpecificProb;
                }
            }

            return [
                'distribution' => $probabilities,
                'value' => $choice,
                'confidence' => round($confidence, 6),
            ];
        }

        if ($attribute->kind === AttributeKind::Score && $answer instanceof ScoreAnswer) {
            $min = (int) ($attribute->scale['min'] ?? 1);
            $remapped = [];
            foreach ($answer->probabilities as $idx => $prob) {
                $remapped[(string) ((int) $idx + $min)] = round((float) $prob, 6);
            }

            $expected = $answer->position + $min;
            $confidence = $answer->confidence > 0.0
                ? $answer->confidence
                : (float) ($remapped !== [] ? max($remapped) : 0.0);

            return [
                'distribution' => $remapped,
                'value' => number_format($expected, 4, '.', ''),
                'confidence' => round($confidence, 6),
            ];
        }

        if ($attribute->kind === AttributeKind::Tag && $answer instanceof NoulAnswer) {
            $p = max(0.0, min(1.0, $answer->probability));

            return [
                'distribution' => [
                    'yes' => round($p, 6),
                    'no' => round(1.0 - $p, 6),
                ],
                'value' => number_format($p, 4, '.', ''),
                'confidence' => round(max($p, 1.0 - $p), 6),
            ];
        }

        return null;
    }
}
