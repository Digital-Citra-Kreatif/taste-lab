<?php

declare(strict_types=1);

namespace App\Services\Taste\Create;

use App\Enums\Taste\AttributeKind;
use App\Models\Taste\Generation;
use App\Models\Taste\TaxonomyAttribute;
use App\Services\Taste\Create\Contracts\GenerationTagger;
use App\Services\Taste\Evaluation\EngineSettingsFactory;
use App\Services\Taste\Evaluation\FeatureSpaceBuilder;
use TasteLab\Ai\Decisions\DecisionsRunner;
use TasteLab\Ai\Models\AiCall;
use TasteLab\Decisions\Answers\ChoiceAnswer;
use TasteLab\Decisions\Answers\NoulAnswer;
use TasteLab\Decisions\Answers\ScoreAnswer;
use TasteLab\Decisions\Facades\Decisions;
use TasteLab\PreferenceEngine\Feature\FeatureSpace;
use TasteLab\PreferenceEngine\Feature\FeatureVector;

/**
 * Production tagger: one Decisions request over the direction's fold
 * screenshot covering the in-model taxonomy attributes, mapped to raw
 * values and encoded with FeatureSpace (same path as library designs).
 */
final readonly class DecisionsGenerationTagger implements GenerationTagger
{
    public function __construct(
        private DecisionsRunner $decisions,
        private FeatureSpaceBuilder $featureSpaces,
        private EngineSettingsFactory $settingsFactory,
    ) {}

    public function tag(Generation $generation, string $foldPngPath): ?FeatureVector
    {
        $session = $generation->profile?->session()->first();

        if ($session === null) {
            return null;
        }

        $taxonomyVersion = $session->taxonomy_version;
        $space = $this->featureSpaces->build($taxonomyVersion);
        $settings = $this->settingsFactory->fromSession($session);

        $attributes = TaxonomyAttribute::query()
            ->forVersion($taxonomyVersion)
            ->inPreferenceModel()
            ->where('kind', '!=', AttributeKind::Measured->value)
            ->ordered()
            ->get();

        if ($attributes->isEmpty()) {
            return null;
        }

        $builder = Decisions::state('Screenshot (1440x900) of a generated web page direction. Tag its design attributes.')
            ->imageFromPath($foldPngPath, 'Generated direction fold screenshot');

        foreach ($attributes as $attribute) {
            $instructions = $attribute->jev_instructions ?: $attribute->label;
            $criteria = is_array($attribute->jev_criteria) ? $attribute->jev_criteria : [];

            match ($attribute->kind) {
                AttributeKind::Choice => $builder->choice(
                    $attribute->key,
                    $instructions,
                    $this->choiceOptions($attribute, $criteria),
                ),
                AttributeKind::Score => $builder->score(
                    $attribute->key,
                    $instructions,
                    $this->scoreLevels($attribute, $criteria),
                ),
                AttributeKind::Tag => $builder->noul(
                    $attribute->key,
                    $instructions,
                    $criteria['yes'] ?? 'The trait is clearly present.',
                    $criteria['no'] ?? 'The trait is absent.',
                ),
                AttributeKind::Measured => null,
            };
        }

        $result = $this->decisions->send(
            $builder,
            task: 'tag_generation',
            related: $generation,
            projectId: $generation->project_id,
            scope: AiCall::SCOPE_CREATE,
        );

        $raw = [];

        foreach ($attributes as $attribute) {
            $key = $attribute->key;

            try {
                $answer = match ($attribute->kind) {
                    AttributeKind::Choice => $result->response->choice($key),
                    AttributeKind::Score => $result->response->score($key),
                    AttributeKind::Tag => $result->response->noul($key),
                    AttributeKind::Measured => null,
                };
            } catch (\Throwable) {
                continue;
            }

            if ($answer instanceof ChoiceAnswer) {
                $raw[$key] = $answer->probabilities;
            } elseif ($answer instanceof ScoreAnswer) {
                $min = (int) (($attribute->scale['min'] ?? 1));
                $raw[$key] = $answer->position + $min;
            } elseif ($answer instanceof NoulAnswer) {
                $raw[$key] = $answer->probability;
            }
        }

        return $space->encode($raw, $settings);
    }

    /**
     * Taxonomy options are stored as key => label maps.
     *
     * @param  array<string, mixed>  $criteria
     * @return array<string, string>
     */
    private function choiceOptions(TaxonomyAttribute $attribute, array $criteria): array
    {
        $options = [];

        foreach ((array) ($attribute->options ?? []) as $key => $label) {
            $optionKey = (string) $key;

            if ($optionKey === '') {
                continue;
            }

            $hint = $criteria[$optionKey] ?? null;
            $options[$optionKey] = is_string($hint) ? $hint : (string) $label;
        }

        return $options !== [] ? $options : ['present' => 'present', 'absent' => 'absent'];
    }

    /**
     * @return array<int, string>
     */
    private function scoreLevels(TaxonomyAttribute $attribute, mixed $criteriaRaw): array
    {
        $criteria = is_array($criteriaRaw) ? $criteriaRaw : [];
        $min = (int) (($attribute->scale['min'] ?? 1));
        $max = (int) (($attribute->scale['max'] ?? 5));
        $levels = [];

        for ($level = $min; $level <= $max; $level++) {
            $hint = $criteria[$level] ?? $criteria[(string) $level] ?? null;
            $levels[$level] = is_string($hint) && $hint !== '' ? $hint : 'Level '.$level;
        }

        return $levels !== [] ? $levels : [1 => 'low', 5 => 'high'];
    }

    public function spaceFor(Generation $generation): ?FeatureSpace
    {
        $session = $generation->profile?->session()->first();

        return $session === null ? null : $this->featureSpaces->build($session->taxonomy_version);
    }
}
