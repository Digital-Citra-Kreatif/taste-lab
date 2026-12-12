<?php

declare(strict_types=1);

namespace TasteLab\Ai\Fake;

use Closure;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Collection;
use Laravel\Ai\Files\Image as AiImage;
use Laravel\Ai\ObjectSchema;
use Laravel\Ai\Responses\Data\GeneratedImage;
use TasteLab\Ai\Logging\AiCallLogger;
use TasteLab\Ai\Tiers\TierClient;
use TasteLab\Ai\Tiers\TierResponse;

/**
 * Deterministic offline tier client (TASTE_FAKE_AI demo mode).
 *
 * Produces plausible structured outputs for the app's known tasks
 * (describe, profile_write, create_brief, create_direction) by reading
 * the JSON payload embedded in the prompt, and falls back to a generic
 * schema-driven generator for unknown structured tasks. Plain text runs
 * return a short demo summary; generated images are solid PNGs.
 */
class FakeTierClient extends TierClient
{
    public const string MODEL = 'fake';

    public function __construct(
        private readonly ?AiCallLogger $logger = null,
    ) {
        // Intentionally does not call the parent constructor.
    }

    /**
     * @param  list<string|AiImage>  $images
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
        $text = $task === 'create_direction' || str_contains($prompt, 'Page direction request')
            ? $this->directionHtml($prompt)
            : $this->plainText($task, $prompt);

        $this->log($task, $tier, $related, $projectId, $scope, $prompt, $text);

        return new TierResponse(
            tier: $tier,
            provider: 'fake',
            model: self::MODEL,
            attempt: 1,
            text: $text,
            inputTokens: 0,
            outputTokens: 0,
            costUsd: 0.0,
            latencyMs: 1,
        );
    }

    /**
     * @param  array<string, Type>|(Closure(JsonSchema): array<string, Type>)  $schema
     * @param  list<string|AiImage>  $images
     * @param  (Closure(array<string, mixed>): list<string>)|null  $validator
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
        $structured = match ($task) {
            'describe' => $this->describeOutput($prompt, $images),
            'profile_write' => $this->profileOutput($prompt),
            'create_brief' => $this->briefOutput($prompt),
            default => $this->genericFromSchema($schema),
        };

        $text = (string) json_encode($structured, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->log($task, $tier, $related, $projectId, $scope, $prompt, $text);

        return new TierResponse(
            tier: $tier,
            provider: 'fake',
            model: self::MODEL,
            attempt: 1,
            text: $text,
            structured: $structured,
            inputTokens: 0,
            outputTokens: 0,
            costUsd: 0.0,
            latencyMs: 1,
        );
    }

    /**
     * @param  list<string|AiImage>  $images
     * @param  'low'|'medium'|'high'|null  $quality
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
        $this->log($task, $tier, $related, $projectId, $scope, $prompt, '');

        $png = $this->pngBytes(800, 600, (int) (crc32($prompt) % 180) + 30);

        return new TierResponse(
            tier: $tier,
            provider: 'fake',
            model: self::MODEL,
            attempt: 1,
            text: '',
            images: new Collection([
                new GeneratedImage(base64_encode($png), 'image/png'),
            ]),
            inputTokens: 0,
            outputTokens: 0,
            costUsd: 0.0,
            latencyMs: 1,
        );
    }

    // -- Task outputs ---------------------------------------------------

    private function plainText(string $task, string $prompt): string
    {
        return 'Demo summary (offline fake AI): the session shows a consistent preference pattern across the designs reviewed so far.';
    }

    /**
     * @param  list<string|AiImage>  $images
     * @return array<string, mixed>
     */
    private function describeOutput(string $prompt, array $images): array
    {
        $imageSeed = '';

        foreach ($images as $image) {
            if (is_string($image)) {
                $imageSeed .= $image.'|';
            }
        }

        $pick = (int) (crc32($prompt.$imageSeed) % 4);

        $headlines = [
            'Editorial split layout with serif display type on a warm off-white ground and hairline rules.',
            'Dark bento grid pairing geometric sans headlines with monospace metadata labels.',
            'Full-bleed photography hero under minimal top navigation over generous negative space.',
            'Swiss-grid showcase with oversized index numerals and sharp zero-radius frames.',
        ];

        $descriptions = [
            'A compact horizontal header links four sections over an uncrowded canvas. Display typography dominates the left column while a framed visual anchor balances the right side with restrained colour contrast, quiet spacing, and minimal decorative chrome. The palette stays warm and close to neutrals, with a single saturated accent reserved for calls to action. Imagery is documentary in character. Details such as rules, indices, and small caps labels give the page an editorial rhythm without visual clutter.',
            'The first screen is organised as a strict modular grid with tabular metadata, oversized numerals, and sharp rectangular frames. Sans-serif headlines sit tight against small mono-spaced labels, while the colour scheme alternates near-black panels with light paper surfaces. Photography is cropped hard into rectangles and never bleeds past the grid lines. The overall mood is technical and precise, with generous margins separating each block and very little ornament beyond hairline borders.',
            'A full-width photographic hero occupies most of the first viewport beneath a slim transparent header. Large serif headlines overlay the image at reduced opacity steps, and a short paragraph plus one pill-shaped call to action sit in the lower left. Below the fold the layout settles into a single calm column with wide line length and muted earth tones. The design relies on scale contrast between the image and the quiet text column rather than decorative elements.',
            'The page opens with a dark, high-contrast panel divided into a bento arrangement of cards of unequal size. Geometric sans headlines scale dramatically against small technical labels, and a single vivid accent colour is reused sparingly for interactive elements. Corners are sharp, borders are visible hairlines, and imagery is limited to abstract product renders. Spacing is dense but disciplined, giving a precise, engineered impression across the whole first screen.',
        ];

        return [
            'headline_summary' => $headlines[$pick],
            'description' => $descriptions[$pick],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function profileOutput(string $prompt): array
    {
        $payload = $this->extractJson($prompt);
        $exporter = is_array($payload['exporter'] ?? null) ? $payload['exporter'] : [];
        $project = is_array($payload['project'] ?? null) ? $payload['project'] : [];
        $valid = is_array($payload['valid_evidence_design_ids'] ?? null) ? $payload['valid_evidence_design_ids'] : [];
        $likeIds = is_array($valid['like'] ?? null) ? array_values(array_filter($valid['like'], 'is_string')) : [];
        $dislikeIds = is_array($valid['dislike'] ?? null) ? array_values(array_filter($valid['dislike'], 'is_string')) : [];
        $mixed = (bool) ($payload['mixed_taste'] ?? false);

        $mapPolar = static function (array $items, array $evidenceIds): array {
            $mapped = [];

            foreach ($items as $item) {
                if (! is_array($item)) {
                    continue;
                }

                $attribute = (string) ($item['attribute'] ?? '');
                $value = (string) ($item['value'] ?? '');

                $mapped[] = [
                    'attribute' => $attribute,
                    'value' => $value,
                    'strength' => max(0.0, min(1.0, (float) ($item['strength'] ?? 0.5))),
                    'confidence' => max(0.0, min(1.0, (float) ($item['confidence'] ?? 0.5))),
                    'why' => sprintf('Consistently favoured across swipes: %s %s.', $attribute === '' ? 'the trait' : $attribute, $value),
                    'evidence' => array_slice($evidenceIds, 0, 2),
                ];
            }

            return $mapped;
        };

        $likes = $mapPolar(is_array($exporter['likes'] ?? null) ? $exporter['likes'] : [], $likeIds);
        $dislikes = $mapPolar(is_array($exporter['dislikes'] ?? null) ? $exporter['dislikes'] : [], $dislikeIds);

        $mapNotes = static function (array $items, string $fallback): array {
            $mapped = [];

            foreach ($items as $item) {
                if (! is_array($item)) {
                    continue;
                }

                $mapped[] = [
                    'attribute' => (string) ($item['attribute'] ?? ''),
                    'note' => (string) ($item['note'] ?? $fallback),
                ];
            }

            return $mapped;
        };

        $neutral = $mapNotes(is_array($exporter['neutral'] ?? null) ? $exporter['neutral'] : [], 'Does not seem to matter much.');
        $unclear = $mapNotes(is_array($exporter['unclear'] ?? null) ? $exporter['unclear'] : [], 'Mixed signals so far; refine with more swipes.');

        $topLike = $likes[0] ?? null;
        $directionName = $topLike !== null
            ? ucwords(str_replace(['_', ':'], ' ', $topLike['value'].' '.$topLike['attribute']))
            : 'Emerging direction';

        $directions = $mixed
            ? [['name' => $directionName, 'share' => 0.55], ['name' => 'Secondary direction', 'share' => 0.45]]
            : [['name' => $directionName, 'share' => 1.0]];

        $projectName = (string) ($project['name'] ?? 'the project');
        $likeLabels = array_map(static fn (array $l): string => $l['value'].' '.$l['attribute'], array_slice($likes, 0, 3));
        $summary = trim(sprintf(
            'For %s, the strongest signals favour %s. (Offline demo profile generated by the fake AI.)',
            $projectName,
            $likeLabels !== [] ? implode(', ', $likeLabels) : 'a clear visual direction',
        ));

        $dos = [];
        foreach (array_slice($likes, 0, 4) as $like) {
            $dos[] = 'Use '.$this->humanize($like['attribute'].':'.$like['value']).'.';
        }
        if ($dos === []) {
            $dos[] = 'Keep the composition consistent with the liked designs.';
        }

        $donts = [];
        foreach (array_slice($dislikes, 0, 4) as $dislike) {
            $donts[] = 'Avoid '.$this->humanize($dislike['attribute'].':'.$dislike['value']).'.';
        }
        if ($donts === []) {
            $donts[] = 'Avoid copying any single reference design.';
        }

        $narrativeLines = ['## Taste direction', '', $summary, ''];
        $narrativeLines[] = '### What is working';
        foreach (array_slice($likes, 0, 4) as $like) {
            $narrativeLines[] = '- '.$this->humanize($like['attribute'].':'.$like['value']).' — '.$like['why'];
        }
        $narrativeLines[] = '';
        $narrativeLines[] = '### What to avoid';
        foreach (array_slice($dislikes, 0, 4) as $dislike) {
            $narrativeLines[] = '- '.$this->humanize($dislike['attribute'].':'.$dislike['value']).'.';
        }
        if ($unclear !== []) {
            $narrativeLines[] = '';
            $narrativeLines[] = '### Still unclear';
            foreach (array_slice($unclear, 0, 3) as $item) {
                $narrativeLines[] = '- '.$this->humanize($item['attribute']).': '.$item['note'];
            }
        }

        return [
            'summary' => $summary,
            'directions' => $directions,
            'likes' => $likes,
            'dislikes' => $dislikes,
            'neutral' => $neutral,
            'unclear' => $unclear,
            'tensions' => [],
            'tokens_direction' => [
                'type' => 'Follow the liked type traits ('.implode(', ', array_map(fn (array $l): string => $this->humanize($l['attribute'].':'.$l['value']), array_slice($likes, 0, 2))).').',
                'palette' => 'Stay close to the palettes of the liked references.',
                'spacing' => 'Match the density and whitespace of the liked references.',
                'radius' => 'Match the corner treatment of the liked references.',
                'imagery' => 'Use imagery in the style of the liked references.',
            ],
            'do' => $dos,
            'dont' => $donts,
            'narrative_md' => implode("\n", $narrativeLines),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function briefOutput(string $prompt): array
    {
        $payload = $this->extractJson($prompt);
        $project = is_array($payload['project'] ?? null) ? $payload['project'] : [];
        $traitMap = is_array($payload['trait_map'] ?? null) ? $payload['trait_map'] : [];
        $disliked = is_array($payload['disliked_traits'] ?? null) ? $payload['disliked_traits'] : [];
        $references = is_array($payload['references'] ?? null) ? $payload['references'] : [];

        $likedTraits = array_keys($traitMap);
        $projectName = (string) ($project['name'] ?? 'the project');
        $likedLabels = $this->traitLabels(array_slice($likedTraits, 0, 6));
        $concept = sprintf(
            'A new direction for %s synthesised from %s, keeping the warm discipline of the references without copying any single one.',
            $projectName,
            $likedLabels !== [] ? implode(', ', array_slice($likedLabels, 0, 3)) : 'several references',
        );

        $bans = [];
        foreach ($disliked as $trait) {
            $label = $this->humanize((string) $trait);
            if ($label !== '') {
                $bans[] = 'no '.strtolower($label);
            }
        }
        if ($bans === []) {
            $bans[] = 'no layout copied from a single reference';
        }

        $palette = $this->paletteFromReferences($references);
        $serif = false;
        foreach ($likedTraits as $trait) {
            if (str_contains($trait, 'serif')) {
                $serif = true;
            }
        }
        $families = $serif ? ['Fraunces', 'Inter'] : ['Inter', 'Fraunces'];

        $sections = [
            ['name' => 'Hero', 'purpose' => 'Introduce the offer and the studio voice', 'copy_points' => ['Headline derived from the brief', 'Short supporting line']],
            ['name' => 'Work', 'purpose' => 'Show selected projects with editorial pacing', 'copy_points' => ['Project list introduction', 'Captions for featured work']],
            ['name' => 'About', 'purpose' => 'Explain who is behind the work', 'copy_points' => ['Short studio statement']],
            ['name' => 'Contact', 'purpose' => 'Invite the next conversation', 'copy_points' => ['Contact call to action']],
        ];

        $colorTokens = [];
        foreach ($palette as $entry) {
            $colorTokens[] = ['name' => $entry['name'], 'hex' => $entry['hex']];
        }

        return [
            'concept' => $concept,
            'sections' => $sections,
            'typography' => [
                'families' => $families,
                'scale_ratio' => 1.25,
                'body_size_px' => 18,
                'notes' => 'Display type for headlines, neutral sans for body copy.',
            ],
            'palette' => $palette,
            'spacing' => [
                'base_px' => 8,
                'scale' => [8, 16, 32, 64],
                'notes' => 'Generous vertical rhythm between sections.',
            ],
            'radius' => 'rounded small (6px)',
            'imagery' => 'Warm editorial photography with soft daylight, cropped to the layout grid.',
            'motion' => 'Quiet fades only; no carousels or autoplay loops.',
            'bans' => $bans,
            'tokens' => [
                'color' => $colorTokens,
                'font_family' => [
                    ['name' => 'display', 'stack' => "'".$families[0]."', serif"],
                    ['name' => 'sans', 'stack' => "'".$families[1]."', sans-serif"],
                ],
                'font_size' => [
                    ['name' => 'body', 'value_px' => 18],
                    ['name' => 'h1', 'value_px' => 56],
                ],
                'spacing' => [
                    ['name' => 'sm', 'value_px' => 8],
                    ['name' => 'md', 'value_px' => 16],
                    ['name' => 'lg', 'value_px' => 32],
                ],
                'border_radius' => [
                    ['name' => 'card', 'value' => '6px'],
                ],
            ],
        ];
    }

    /**
     * @param  array<mixed>  $references
     * @return list<array{name: string, hex: string, role: string}>
     */
    private function paletteFromReferences(array $references): array
    {
        $hexes = [];

        $collect = static function (mixed $value) use (&$collect, &$hexes): void {
            if (is_string($value) && preg_match('/^#[0-9a-fA-F]{6}$/', trim($value)) === 1) {
                $hex = strtolower(trim($value));

                if (! in_array($hex, $hexes, true)) {
                    $hexes[] = $hex;
                }

                return;
            }

            if (is_array($value)) {
                foreach ($value as $item) {
                    $collect($item);
                }
            }
        };

        foreach ($references as $reference) {
            if (is_array($reference)) {
                $collect($reference['branding'] ?? null);
            }
        }

        // Assign roles by luminance/saturation, never by collection order:
        // the first reference colour is often a dark brand colour, which
        // used to become the page background under equally dark text.
        $fallback = [
            'background' => '#f7f2ea',
            'text' => '#1d1710',
            'accent' => '#b5502a',
            'muted' => '#6b6259',
        ];

        $byLuminance = $hexes;
        usort($byLuminance, fn (string $a, string $b): int => $this->relativeLuminance($b) <=> $this->relativeLuminance($a));

        $background = $fallback['background'];
        foreach ($byLuminance as $hex) {
            if ($this->relativeLuminance($hex) >= 0.5) {
                $background = $hex;
                break;
            }
        }

        $text = $fallback['text'];
        foreach (array_reverse($byLuminance) as $hex) {
            if ($hex !== $background && $this->relativeLuminance($hex) <= 0.25
                && $this->contrastRatio($hex, $background) >= 4.5) {
                $text = $hex;
                break;
            }
        }

        $saturation = function (string $hex): float {
            $rgb = $this->hexToRgb($hex) ?? [0, 0, 0];

            return (max($rgb) - min($rgb)) / 255;
        };

        $accentCandidates = array_values(array_filter(
            $hexes,
            fn (string $hex): bool => $hex !== $background && $hex !== $text,
        ));
        usort($accentCandidates, fn (string $a, string $b): int => $saturation($b) <=> $saturation($a));

        $accent = $this->meetContrast($accentCandidates[0] ?? $fallback['accent'], $background, 4.5);

        $mutedCandidates = array_values(array_filter(
            $hexes,
            fn (string $hex): bool => $hex !== $background && $hex !== $text && $hex !== ($accentCandidates[0] ?? null),
        ));
        $muted = $this->meetContrast($mutedCandidates[0] ?? $fallback['muted'], $background, 4.5);

        return [
            ['name' => 'paper', 'hex' => $background, 'role' => 'background'],
            ['name' => 'ink', 'hex' => $this->meetContrast($text, $background, 4.5), 'role' => 'text'],
            ['name' => 'accent', 'hex' => $accent, 'role' => 'accent'],
            ['name' => 'muted', 'hex' => $muted, 'role' => 'muted'],
        ];
    }

    private function directionHtml(string $prompt): string
    {
        $payload = $this->extractJson($prompt);
        $brief = is_array($payload['brief'] ?? null) ? $payload['brief'] : [];
        $index = is_int($payload['direction_index'] ?? null) ? $payload['direction_index'] : 1;
        $leaning = is_array($payload['leaning_traits'] ?? null) ? $payload['leaning_traits'] : [];

        $concept = (string) ($brief['concept'] ?? 'A considered direction shaped by the confirmed taste profile.');
        $palette = is_array($brief['palette'] ?? null) ? $brief['palette'] : [];
        $byRole = [];
        foreach ($palette as $entry) {
            if (is_array($entry)) {
                $byRole[(string) ($entry['role'] ?? '')] = (string) ($entry['hex'] ?? '#111111');
            }
        }

        // Never trust palette roles blindly: a dark "background" with dark
        // "text" (or a pale accent on a pale ground) renders unreadable.
        // Validate every hex and bend ink/accent/muted until each meets
        // a 4.5:1 contrast ratio against the background.
        $bg = $this->hexToRgb((string) ($byRole['background'] ?? '')) !== null
            ? (string) $byRole['background']
            : '#f7f2ea';
        $ink = $this->meetContrast(
            $this->hexToRgb((string) ($byRole['text'] ?? '')) !== null ? (string) $byRole['text'] : '#1d1710',
            $bg,
            4.5,
        );
        $accent = $this->meetContrast(
            $this->hexToRgb((string) ($byRole['accent'] ?? '')) !== null ? (string) $byRole['accent'] : '#b5502a',
            $bg,
            4.5,
        );
        $muted = $this->meetContrast(
            $this->hexToRgb((string) ($byRole['muted'] ?? '')) !== null ? (string) $byRole['muted'] : $ink,
            $bg,
            4.5,
        );
        $onAccent = $this->contrastRatio('#ffffff', $accent) >= 4.5
            ? '#ffffff'
            : $this->meetContrast('#ffffff', $accent, 4.5);
        $accentTintRgb = $this->blendRgb($this->hexToRgb($accent) ?? [181, 80, 42], 0.45);
        $accentTint = sprintf('#%02x%02x%02x', $accentTintRgb[0], $accentTintRgb[1], $accentTintRgb[2]);

        $typography = is_array($brief['typography'] ?? null) ? $brief['typography'] : [];
        $families = is_array($typography['families'] ?? null) ? $typography['families'] : ['Fraunces', 'Inter'];
        $cleanFamily = static fn (string $family): string => trim((string) preg_replace('/[^A-Za-z0-9 ,\\-]/', '', $family));
        $display = $cleanFamily((string) ($families[0] ?? 'Georgia')) ?: 'Georgia';
        $sans = $cleanFamily((string) ($families[1] ?? 'Inter')) ?: 'Inter';
        $imagery = is_string($brief['imagery'] ?? null) && $brief['imagery'] !== ''
            ? (string) $brief['imagery']
            : 'Warm editorial photography with soft daylight, cropped to the layout grid.';
        $sections = is_array($brief['sections'] ?? null) ? $brief['sections'] : [];
        $sectionHtml = '';
        foreach ($sections as $section) {
            if (! is_array($section)) {
                continue;
            }
            $points = is_array($section['copy_points'] ?? null)
                ? implode(' ', array_map(static fn (mixed $p): string => (string) $p, $section['copy_points']))
                : '';

            $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower((string) ($section['name'] ?? ''))), '-');

            $sectionHtml .= '<section'.($slug !== '' ? ' id="'.$this->esc($slug).'"' : '').'><h2>'.$this->esc((string) ($section['name'] ?? '')).'</h2>'
                .'<p>'.$this->esc((string) ($section['purpose'] ?? '')).'</p>'
                .($points !== '' ? '<p>'.$this->esc($points).'</p>' : '')
                .'</section>';
        }
        if ($sectionHtml === '') {
            $sectionHtml = '<section><h2>Overview</h2><p>'.$this->esc($concept).'</p></section>';
        }

        $leanLabels = $this->traitLabels($leaning);
        $leanText = $leanLabels !== []
            ? 'Leans on: '.implode(', ', $leanLabels).'.'
            : '';

        $leanHtml = $leanText !== '' ? '<p class="traits">'.$this->esc($leanText).'</p>' : '';
        $layoutClass = $index % 2 === 0 ? 'split' : 'stacked';

        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>Direction {$index}</title>
<style>
* { box-sizing:border-box; }
body { margin:0; font-family:'{$sans}',sans-serif; background:{$bg}; color:{$ink}; }
nav.topbar { display:flex; align-items:center; justify-content:space-between; gap:24px; padding:20px 64px; border-bottom:1px solid {$muted}; }
nav.topbar .brand { font-family:'{$display}',serif; font-size:20px; font-weight:700; }
nav.topbar .links { display:flex; gap:28px; font-size:14px; }
nav.topbar a { color:{$ink}; text-decoration:none; }
.hero { display:grid; grid-template-columns:1.15fr .85fr; gap:48px; align-items:center; padding:56px 64px 64px; }
.hero.stacked { grid-template-columns:1fr; }
p.kicker { color:{$accent}; font-size:13px; font-weight:700; letter-spacing:.18em; text-transform:uppercase; margin:0 0 18px; }
h1 { font-family:'{$display}',serif; font-size:56px; line-height:1.05; margin:0 0 24px; }
p.lede { font-size:20px; line-height:1.5; max-width:34em; margin:0 0 28px; }
p.traits { color:{$accent}; font-size:14px; letter-spacing:.02em; margin:0 0 28px; }
.actions { display:flex; flex-wrap:wrap; gap:14px; }
a.button { display:inline-block; padding:13px 26px; border-radius:999px; background:{$accent}; color:{$onAccent}; font-size:15px; font-weight:600; text-decoration:none; }
a.button.ghost { background:transparent; color:{$ink}; border:1px solid {$ink}; }
figure.visual { margin:0; }
.visual .frame { height:340px; border-radius:18px; background:linear-gradient(150deg, {$accentTint}, {$accent}); position:relative; overflow:hidden; }
.visual .arch { position:absolute; left:18%; right:18%; top:22%; bottom:0; border-radius:999px 999px 0 0; background:{$accentTint}; opacity:.85; }
.visual .sun { position:absolute; width:110px; height:110px; border-radius:50%; background:{$bg}; right:14%; top:12%; }
.visual figcaption { color:{$muted}; font-size:13px; margin-top:12px; }
section { padding:48px 64px; border-top:1px solid {$muted}; }
section p { font-size:17px; line-height:1.55; max-width:42em; }
h2 { font-family:'{$display}',serif; font-size:28px; margin:0 0 12px; }
footer { padding:28px 64px 40px; border-top:1px solid {$muted}; color:{$muted}; font-size:13px; }
@media (max-width:760px) {
nav.topbar { padding:16px 24px; }
nav.topbar .links { gap:16px; font-size:13px; }
.hero, .hero.stacked { grid-template-columns:1fr; padding:36px 24px 44px; gap:32px; }
h1 { font-size:36px; }
.visual .frame { height:240px; }
section { padding:36px 24px; }
footer { padding:24px 24px 32px; }
}
</style>
</head>
<body id="top">
<nav class="topbar"><span class="brand">Studio</span><span class="links"><a href="#work">Work</a><a href="#about">About</a><a href="#contact">Contact</a></span></nav>
<header class="hero {$layoutClass}" id="hero">
<div>
<p class="kicker">Direction {$index} — concept</p>
<h1>Direction {$index}: a considered opening</h1>
<p class="lede">{$this->esc($concept)}</p>
{$leanHtml}
<div class="actions"><a class="button" href="#work">See featured work</a><a class="button ghost" href="#contact">Start a project</a></div>
</div>
<figure class="visual"><div class="frame"><div class="sun"></div><div class="arch"></div></div><figcaption>{$this->esc($imagery)}</figcaption></figure>
</header>
<main>
{$sectionHtml}
</main>
<footer><p>Direction {$index} — synthesised from several references, never copied from one.</p></footer>
</body>
</html>
HTML;
    }

    // -- Generic schema fallback ---------------------------------------

    /**
     * @param  array<string, Type>|(Closure(JsonSchema): array<string, Type>)  $schema
     * @return array<string, mixed>
     */
    private function genericFromSchema(array|Closure $schema): array
    {
        $factory = new JsonSchemaTypeFactory;
        $properties = is_callable($schema) ? $schema($factory) : $schema;

        /** @var array<string, mixed> $jsonSchema */
        $jsonSchema = (new ObjectSchema($properties))->toSchema();

        $value = $this->valueFromNode($jsonSchema);

        return is_array($value) ? $value : [];
    }

    /**
     * @param  array<string, mixed>  $node
     */
    private function valueFromNode(array $node): mixed
    {
        if (is_array($node['enum'] ?? null) && $node['enum'] !== []) {
            $first = $node['enum'][0];

            return is_scalar($first) ? $first : 'demo';
        }

        $type = $node['type'] ?? null;

        if (is_array($type)) {
            foreach ($type as $candidate) {
                if ($candidate !== 'null') {
                    $type = $candidate;
                    break;
                }
            }
        }

        if ($type === 'object' || isset($node['properties'])) {
            $out = [];
            $props = is_array($node['properties'] ?? null) ? $node['properties'] : [];

            foreach ($props as $key => $propSchema) {
                if (is_array($propSchema)) {
                    $out[(string) $key] = $this->valueFromNode($propSchema);
                }
            }

            return $out;
        }

        if ($type === 'array') {
            $items = is_array($node['items'] ?? null) ? $node['items'] : [];
            $count = max(1, (int) ($node['minItems'] ?? 1));
            $item = $items !== [] ? $this->valueFromNode($items) : 'demo item';

            return array_fill(0, $count, $item);
        }

        if ($type === 'boolean') {
            return true;
        }

        if ($type === 'integer') {
            $min = isset($node['minimum']) && is_numeric($node['minimum']) ? (int) $node['minimum'] : 0;
            $value = $min;

            if (isset($node['maximum']) && is_numeric($node['maximum'])) {
                $max = (int) $node['maximum'];
                $value = max($min, min($max, $min + (($max - $min) / 2) > 0 ? $min + 1 : $min));
                if ($max > $min && $value === $min) {
                    $value = $min + 1;
                }
                if ($value > $max) {
                    $value = $max;
                }
            }

            return $value;
        }

        if ($type === 'number') {
            $min = isset($node['minimum']) && is_numeric($node['minimum']) ? (float) $node['minimum'] : 0.0;
            $max = isset($node['maximum']) && is_numeric($node['maximum']) ? (float) $node['maximum'] : $min + 1.0;

            return $min + (($max - $min) / 2);
        }

        $str = 'Demo value';
        $minLen = (int) ($node['minLength'] ?? 0);
        while (mb_strlen($str) < $minLen) {
            $str .= ' demo';
        }

        return $str;
    }

    // -- Helpers --------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function extractJson(string $text): array
    {
        $start = strpos($text, '{');
        $end = strrpos($text, '}');

        if ($start === false || $end === false || $end <= $start) {
            return [];
        }

        $decoded = json_decode(substr($text, $start, $end - $start + 1), true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Readable, de-duplicated labels for feature keys, dropping the
     * intercept and any key that humanizes to nothing.
     *
     * @param  array<mixed>  $traits
     * @return list<string>
     */
    private function traitLabels(array $traits): array
    {
        $labels = [];

        foreach ($traits as $trait) {
            if (! is_string($trait)) {
                continue;
            }

            $label = $this->humanize($trait);

            if ($label !== '' && ! in_array($label, $labels, true)) {
                $labels[] = $label;
            }
        }

        return $labels;
    }

    /**
     * Readable label for a feature key (`attribute`, `attribute:value`, or
     * a bare score/tag feature such as `density`), using the taxonomy v1
     * attribute and option/scale labels. The intercept (`bias`/`_bias`)
     * is not a design trait and yields an empty string so callers can
     * filter it out; unknown keys fall back to a single headline of the
     * key — never the value repeated next to the key (`Density density`).
     */
    private function humanize(string $feature): string
    {
        $feature = trim($feature);

        if ($feature === '' || $feature === 'bias' || $feature === '_bias') {
            return '';
        }

        $parts = explode(':', $feature, 2);
        $attribute = trim($parts[0]);
        $rawValue = isset($parts[1]) ? trim($parts[1]) : null;

        $taxonomy = $this->taxonomyLabels()[$attribute] ?? null;
        $label = $taxonomy['label']
            ?? trim(ucfirst(str_replace('_', ' ', $attribute)));

        if ($rawValue === null || $rawValue === '') {
            return $label;
        }

        $valueLabel = $taxonomy['options'][$rawValue]
            ?? $taxonomy['scale_labels'][$rawValue]
            ?? trim(ucfirst((string) preg_replace('/\b3d\b/i', '3D', str_replace('_', ' ', $rawValue))));

        if ($label === '' || strcasecmp($valueLabel, $label) === 0) {
            return $label !== '' ? $label : $valueLabel;
        }

        return $label.': '.$valueLabel;
    }

    /**
     * Taxonomy v1 labels keyed by attribute key, read from the seeder
     * definition so demo copy always uses the canonical taxonomy labels.
     *
     * @return array<string, array{label: string, options: array<string, string>, scale_labels: array<string, string>}>
     */
    private function taxonomyLabels(): array
    {
        static $cache = null;

        if ($cache !== null) {
            return $cache;
        }

        $cache = [];
        $path = dirname(__DIR__, 3).'/database/seeders/taxonomy_v1.php';

        if (! is_file($path)) {
            return $cache;
        }

        $definitions = require $path;

        if (! is_array($definitions)) {
            return $cache;
        }

        foreach ($definitions as $definition) {
            if (! is_array($definition)) {
                continue;
            }

            $key = $definition['key'] ?? null;
            $label = $definition['label'] ?? null;

            if (! is_string($key) || ! is_string($label)) {
                continue;
            }

            $options = [];
            if (is_array($definition['options'] ?? null)) {
                foreach ($definition['options'] as $optionKey => $optionLabel) {
                    if (is_string($optionLabel)) {
                        $options[(string) $optionKey] = $optionLabel;
                    }
                }
            }

            $scaleLabels = [];
            $scale = $definition['scale'] ?? null;
            if (is_array($scale) && is_array($scale['labels'] ?? null)) {
                foreach ($scale['labels'] as $level => $levelLabel) {
                    if (is_string($levelLabel)) {
                        $scaleLabels[(string) $level] = $levelLabel;
                    }
                }
            }

            $cache[$key] = [
                'label' => $label,
                'options' => $options,
                'scale_labels' => $scaleLabels,
            ];
        }

        return $cache;
    }

    /**
     * @return array{0: int, 1: int, 2: int}|null
     */
    private function hexToRgb(string $hex): ?array
    {
        if (preg_match('/^#([0-9a-fA-F]{6})$/', trim($hex), $matches) !== 1) {
            return null;
        }

        return [
            (int) hexdec(substr($matches[1], 0, 2)),
            (int) hexdec(substr($matches[1], 2, 2)),
            (int) hexdec(substr($matches[1], 4, 2)),
        ];
    }

    /**
     * WCAG relative luminance of a 6-digit hex color (0 black .. 1 white).
     */
    private function relativeLuminance(string $hex): float
    {
        $rgb = $this->hexToRgb($hex) ?? [0, 0, 0];

        $channel = static fn (int $value): float => ($value / 255) <= 0.03928
            ? ($value / 255) / 12.92
            : ((($value / 255) + 0.055) / 1.055) ** 2.4;

        return 0.2126 * $channel($rgb[0]) + 0.7152 * $channel($rgb[1]) + 0.0722 * $channel($rgb[2]);
    }

    private function contrastRatio(string $first, string $second): float
    {
        $l1 = $this->relativeLuminance($first);
        $l2 = $this->relativeLuminance($second);

        return (max($l1, $l2) + 0.05) / (min($l1, $l2) + 0.05);
    }

    /**
     * Blend $hex toward black (on light grounds) or white (on dark
     * grounds) in small steps until it reaches the contrast ratio
     * against $against. Guarantees demo direction text is readable
     * whatever palette the references contributed.
     */
    private function meetContrast(string $hex, string $against, float $minimum): string
    {
        $rgb = $this->hexToRgb($hex) ?? [0, 0, 0];
        $target = $this->relativeLuminance($against) > 0.5 ? [0, 0, 0] : [255, 255, 255];

        $current = $hex;

        for ($i = 0; $i < 24 && $this->contrastRatio($current, $against) < $minimum; $i++) {
            foreach ($rgb as $index => $value) {
                $rgb[$index] = (int) round($value + (($target[$index] - $value) * 0.12));
            }
            $current = sprintf('#%02x%02x%02x', $rgb[0], $rgb[1], $rgb[2]);
        }

        return $current;
    }

    /**
     * @param  array{0: int, 1: int, 2: int}  $rgb
     * @return array{0: int, 1: int, 2: int}
     */
    private function blendRgb(array $rgb, float $towardWhite): array
    {
        return [
            (int) round($rgb[0] + ((255 - $rgb[0]) * $towardWhite)),
            (int) round($rgb[1] + ((255 - $rgb[1]) * $towardWhite)),
            (int) round($rgb[2] + ((255 - $rgb[2]) * $towardWhite)),
        ];
    }

    private function esc(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }

    private function pngBytes(int $width, int $height, int $shade): string
    {
        $shade = max(0, min(200, $shade));
        $img = imagecreatetruecolor(max(1, $width), max(1, $height));
        $bg = imagecolorallocate($img, $shade, $shade + 10, $shade + 20);

        if ($bg !== false) {
            imagefill($img, 0, 0, $bg);
        }

        ob_start();
        imagepng($img);
        $bytes = (string) ob_get_clean();
        imagedestroy($img);

        return $bytes;
    }

    private function log(?string $task, ?string $tier, ?Model $related, ?string $projectId, ?string $scope, string $prompt, string $response): void
    {
        if ($this->logger === null || $task === null) {
            return;
        }

        $this->logger->record(
            task: $task,
            tier: $tier ?? 'cheap',
            provider: 'fake',
            model: self::MODEL,
            attempt: 1,
            success: true,
            statusCode: 200,
            costUsd: 0.0,
            latencyMs: 1,
            related: $related,
            projectId: $projectId,
            scope: $scope,
            promptBody: $prompt,
            responseBody: $response,
            meta: ['fake_ai' => true],
        );
    }
}
