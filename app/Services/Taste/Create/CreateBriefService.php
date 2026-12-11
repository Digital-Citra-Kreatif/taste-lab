<?php

declare(strict_types=1);

namespace App\Services\Taste\Create;

use App\Models\Taste\Profile;
use App\Models\Taste\Project;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\JsonSchema\Types\Type;
use TasteLab\Ai\Models\AiCall;
use TasteLab\Ai\Tiers\TierClient;

/**
 * Generates the design brief + tokens on the `create` tier (SPEC §10.2.3).
 * TierClient::runStructured provides the one repair retry with validation
 * errors, then failover, exactly like the profile writer (§9.1).
 */
final readonly class CreateBriefService
{
    public function __construct(
        private TierClient $tiers,
    ) {}

    /**
     * @param  array<string, array{reference_id: string, score: float}>  $traitMap
     * @param  list<string>  $dislikedTraits  feature names the user dislikes (→ bans)
     * @param  list<array<string, mixed>>  $references  reference summaries with measured data
     * @return array<string, mixed> brief + tokens payload
     */
    public function generate(
        Project $project,
        Profile $profile,
        array $traitMap,
        array $dislikedTraits,
        array $references,
        ?Model $related = null,
    ): array {
        $prompt = $this->buildPrompt($project, $traitMap, $dislikedTraits, $references);

        $response = $this->tiers->runStructured(
            tier: 'create',
            task: 'create_brief',
            prompt: $prompt,
            schema: $this->outputSchema(),
            instructions: $this->systemInstructions(),
            validator: function (array $structured) use ($dislikedTraits): array {
                $errors = [];
                $bans = $structured['bans'] ?? [];

                if ($dislikedTraits !== [] && (! is_array($bans) || $bans === [])) {
                    $errors[] = 'bans must be a non-empty list derived from the disliked traits: '.implode(', ', $dislikedTraits).'.';
                }

                $palette = $structured['palette'] ?? [];

                if (is_array($palette)) {
                    foreach ($palette as $index => $entry) {
                        $hex = is_array($entry) ? (string) ($entry['hex'] ?? '') : '';

                        if (preg_match('/^#[0-9a-fA-F]{6}$/', $hex) !== 1) {
                            $errors[] = sprintf('palette[%d].hex must be a 6-digit hex color, got [%s].', $index, $hex);
                        }
                    }
                }

                $tokens = $structured['tokens'] ?? null;

                if (! is_array($tokens) || $tokens === []) {
                    $errors[] = 'tokens must be a non-empty object.';
                }

                return $errors;
            },
            related: $related,
            projectId: $project->id,
            scope: AiCall::SCOPE_CREATE,
        );

        /** @var array<string, mixed> $structured */
        $structured = $response->structured ?? [];

        $structured['model'] = $response->model;
        $structured['tier'] = $response->tier;

        return $structured;
    }

    /**
     * @return \Closure(JsonSchema): array<string, Type>
     */
    private function outputSchema(): \Closure
    {
        return static function (JsonSchema $schema): array {
            return [
                'concept' => $schema->string()->required(),
                'sections' => $schema->array()->items(
                    $schema->object([
                        'name' => $schema->string()->required(),
                        'purpose' => $schema->string()->required(),
                        'copy_points' => $schema->array()->items($schema->string())->required(),
                    ]),
                )->min(1)->required(),
                'typography' => $schema->object([
                    'families' => $schema->array()->items($schema->string())->min(1)->required(),
                    'scale_ratio' => $schema->number()->required(),
                    'body_size_px' => $schema->number()->required(),
                    'notes' => $schema->string()->required(),
                ])->required(),
                'palette' => $schema->array()->items(
                    $schema->object([
                        'name' => $schema->string()->required(),
                        'hex' => $schema->string()->required(),
                        'role' => $schema->string()->required(),
                    ]),
                )->min(1)->required(),
                'spacing' => $schema->object([
                    'base_px' => $schema->number()->required(),
                    'scale' => $schema->array()->items($schema->number())->min(1)->required(),
                    'notes' => $schema->string()->required(),
                ])->required(),
                'radius' => $schema->string()->required(),
                'imagery' => $schema->string()->required(),
                'motion' => $schema->string()->required(),
                'bans' => $schema->array()->items($schema->string())->required(),
                'tokens' => $schema->object([
                    'color' => $schema->array()->items(
                        $schema->object([
                            'name' => $schema->string()->required(),
                            'hex' => $schema->string()->required(),
                        ]),
                    )->required(),
                    'font_family' => $schema->array()->items(
                        $schema->object([
                            'name' => $schema->string()->required(),
                            'stack' => $schema->string()->required(),
                        ]),
                    )->required(),
                    'font_size' => $schema->array()->items(
                        $schema->object([
                            'name' => $schema->string()->required(),
                            'value_px' => $schema->number()->required(),
                        ]),
                    )->required(),
                    'spacing' => $schema->array()->items(
                        $schema->object([
                            'name' => $schema->string()->required(),
                            'value_px' => $schema->number()->required(),
                        ]),
                    )->required(),
                    'border_radius' => $schema->array()->items(
                        $schema->object([
                            'name' => $schema->string()->required(),
                            'value' => $schema->string()->required(),
                        ]),
                    )->required(),
                ])->required(),
            ];
        };
    }

    private function systemInstructions(): string
    {
        return <<<'TEXT'
You are a senior web design director producing a design brief and design tokens.
Strictly obey these rules:
1. Return ONLY valid JSON matching the required schema.
2. Synthesize from ALL listed references via the trait map; never copy a single reference.
3. `bans` MUST be explicit, enforceable design bans derived from the disliked traits (e.g. "no equal card grids", "no pill buttons", "no stat boxes" when those traits are disliked). Never return an empty bans list when dislikes are given.
4. Typography families must be Google Fonts families or families measured on the references.
5. Palette entries need 6-digit hex colors with clear roles (background, ink, accent, ...).
6. Tokens must mirror typography/palette/spacing/radius above so exports stay consistent.
TEXT;
    }

    /**
     * @param  array<string, array{reference_id: string, score: float}>  $traitMap
     * @param  list<string>  $dislikedTraits
     * @param  list<array<string, mixed>>  $references
     */
    private function buildPrompt(Project $project, array $traitMap, array $dislikedTraits, array $references): string
    {
        $payload = [
            'project' => [
                'name' => $project->name,
                'client_name' => $project->client_name,
                'industry' => $project->industry,
                'brief' => $project->brief,
            ],
            'trait_map' => $traitMap,
            'disliked_traits' => $dislikedTraits,
            'references' => $references,
        ];

        return "Design brief request:\n".json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n\nProduce the brief and tokens JSON now.";
    }
}
