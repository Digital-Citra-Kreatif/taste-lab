<?php

declare(strict_types=1);

namespace App\Services\Taste\Create;

use Illuminate\Database\Eloquent\Model;
use RuntimeException;
use TasteLab\Ai\Models\AiCall;
use TasteLab\Ai\Tiers\TierClient;

/**
 * Generates one static HTML page direction on the `create` tier
 * (SPEC §10.2.4), with self-contained HTML validation and one repair
 * retry carrying the validation errors (mirroring TierClient structured).
 */
final readonly class DirectionGenerationService
{
    public function __construct(
        private TierClient $tiers,
        private HtmlDirectionValidator $validator,
    ) {}

    /**
     * @param  array<string, mixed>  $brief  brief + tokens payload from CreateBriefService
     * @param  list<string>  $leaningTraits  traits this direction leans on
     * @param  string|null  $avoidReference  reference id/site name to explicitly avoid (clone regeneration, §10.3)
     * @return array{html: string, model: string, tier: string}
     */
    public function generate(
        array $brief,
        int $directionIndex,
        array $leaningTraits,
        ?string $avoidReference = null,
        ?Model $related = null,
        ?string $projectId = null,
    ): array {
        $prompt = $this->buildPrompt($brief, $directionIndex, $leaningTraits, $avoidReference);
        $errors = [];

        for ($attempt = 0; $attempt < 2; $attempt++) {
            $currentPrompt = $attempt === 0
                ? $prompt
                : $prompt."\n\nYour previous HTML failed validation with these errors:\n- ".implode("\n- ", $errors)."\n\nReturn only corrected, complete HTML.";

            $response = $this->tiers->run(
                tier: 'create',
                task: 'create_direction',
                prompt: $currentPrompt,
                instructions: $this->systemInstructions(),
                related: $related,
                projectId: $projectId,
                scope: AiCall::SCOPE_CREATE,
            );

            $html = $this->extractHtml($response->text);
            $errors = $this->validator->validate($html);

            if ($errors === []) {
                return ['html' => $html, 'model' => $response->model, 'tier' => $response->tier];
            }
        }

        throw new RuntimeException('Direction HTML failed self-contained validation: '.implode(' | ', $errors));
    }

    public function extractHtml(string $text): string
    {
        $trimmed = trim($text);

        if (preg_match('/```(?:html)?\s*(.*?)```/is', $trimmed, $matches) === 1) {
            return trim($matches[1]);
        }

        $start = stripos($trimmed, '<!DOCTYPE');
        $htmlStart = stripos($trimmed, '<html');

        $offset = $start !== false ? $start : $htmlStart;

        if ($offset !== false) {
            return trim(substr($trimmed, $offset));
        }

        return $trimmed;
    }

    private function systemInstructions(): string
    {
        return <<<'TEXT'
You are a senior web designer building ONE static HTML page direction.
Strictly obey these rules:
1. Output ONLY a complete HTML document. No markdown fences, no commentary.
2. Inline CSS in a single <style> element. No frameworks, no <script> elements, no event-handler attributes, no iframes/objects/embeds, and no external files or URLs of any kind (no web fonts, stylesheets, or remote images; use system font stacks, CSS gradients/placeholders, inline SVG, local relative assets, or inline raster data URIs).
4. Use real copy derived from the brief sections. Never lorem ipsum.
5. Respect every ban in the brief exactly.
6. Synthesize the trait map across several references; do not copy any single reference's layout.
TEXT;
    }

    /**
     * @param  array<string, mixed>  $brief
     * @param  list<string>  $leaningTraits
     */
    private function buildPrompt(array $brief, int $directionIndex, array $leaningTraits, ?string $avoidReference): string
    {
        $payload = [
            'direction_index' => $directionIndex,
            'leaning_traits' => $leaningTraits,
            'brief' => array_intersect_key($brief, array_flip([
                'concept', 'sections', 'typography', 'palette', 'spacing', 'radius', 'imagery', 'motion', 'bans', 'tokens',
            ])),
        ];

        $prompt = "Page direction request (direction #{$directionIndex}):\n"
            .json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
            ."\n\nLean explicitly on these traits: ".implode(', ', $leaningTraits).'.';

        if ($avoidReference !== null && $avoidReference !== '') {
            $prompt .= "\n\nIMPORTANT: A previous version of this direction was too close to reference {$avoidReference}. "
                .'Deliberately change the layout, composition and visual treatment so it no longer resembles that reference, while keeping the same traits and bans.';
        }

        return $prompt;
    }
}
