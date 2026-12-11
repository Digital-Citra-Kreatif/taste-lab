<?php

declare(strict_types=1);

namespace App\Services\Taste\Create;

/**
 * Exports brief tokens as W3C design tokens JSON and CSS custom
 * properties, and the brief as Markdown (SPEC §10.5).
 */
final class TokenExporter
{
    /**
     * @param  array<string, mixed>  $brief
     * @return array<string, mixed>
     */
    public function toW3cJson(array $brief): array
    {
        $tokens = is_array($brief['tokens'] ?? null) ? $brief['tokens'] : [];
        $out = [];

        $color = [];

        foreach (($tokens['color'] ?? []) as $entry) {
            if (is_array($entry) && isset($entry['name'], $entry['hex'])) {
                $color[(string) $entry['name']] = [
                    '$value' => (string) $entry['hex'],
                    '$type' => 'color',
                ];
            }
        }

        if ($color !== []) {
            $out['color'] = $color;
        }

        $fontFamily = [];

        foreach (($tokens['font_family'] ?? []) as $entry) {
            if (is_array($entry) && isset($entry['name'], $entry['stack'])) {
                $fontFamily[(string) $entry['name']] = [
                    '$value' => (string) $entry['stack'],
                    '$type' => 'fontFamily',
                ];
            }
        }

        if ($fontFamily !== []) {
            $out['fontFamily'] = $fontFamily;
        }

        $fontSize = [];

        foreach (($tokens['font_size'] ?? []) as $entry) {
            if (is_array($entry) && isset($entry['name'], $entry['value_px'])) {
                $fontSize[(string) $entry['name']] = [
                    '$value' => ((float) $entry['value_px']).'px',
                    '$type' => 'dimension',
                ];
            }
        }

        if ($fontSize !== []) {
            $out['fontSize'] = $fontSize;
        }

        $spacing = [];

        foreach (($tokens['spacing'] ?? []) as $entry) {
            if (is_array($entry) && isset($entry['name'], $entry['value_px'])) {
                $spacing[(string) $entry['name']] = [
                    '$value' => ((float) $entry['value_px']).'px',
                    '$type' => 'dimension',
                ];
            }
        }

        if ($spacing !== []) {
            $out['spacing'] = $spacing;
        }

        $radius = [];

        foreach (($tokens['border_radius'] ?? []) as $entry) {
            if (is_array($entry) && isset($entry['name'], $entry['value'])) {
                $radius[(string) $entry['name']] = [
                    '$value' => (string) $entry['value'],
                    '$type' => 'dimension',
                ];
            }
        }

        if ($radius !== []) {
            $out['borderRadius'] = $radius;
        }

        return $out;
    }

    /**
     * CSS custom properties (kebab-cased token names).
     *
     * @param  array<string, mixed>  $brief
     */
    public function toCss(array $brief): string
    {
        $tokens = is_array($brief['tokens'] ?? null) ? $brief['tokens'] : [];
        $lines = [':root {'];

        foreach (($tokens['color'] ?? []) as $entry) {
            if (is_array($entry) && isset($entry['name'], $entry['hex'])) {
                $lines[] = sprintf('  --color-%s: %s;', self::kebab((string) $entry['name']), (string) $entry['hex']);
            }
        }

        foreach (($tokens['font_family'] ?? []) as $entry) {
            if (is_array($entry) && isset($entry['name'], $entry['stack'])) {
                $lines[] = sprintf('  --font-%s: %s;', self::kebab((string) $entry['name']), (string) $entry['stack']);
            }
        }

        foreach (($tokens['font_size'] ?? []) as $entry) {
            if (is_array($entry) && isset($entry['name'], $entry['value_px'])) {
                $lines[] = sprintf('  --font-size-%s: %spx;', self::kebab((string) $entry['name']), (float) $entry['value_px']);
            }
        }

        foreach (($tokens['spacing'] ?? []) as $entry) {
            if (is_array($entry) && isset($entry['name'], $entry['value_px'])) {
                $lines[] = sprintf('  --spacing-%s: %spx;', self::kebab((string) $entry['name']), (float) $entry['value_px']);
            }
        }

        foreach (($tokens['border_radius'] ?? []) as $entry) {
            if (is_array($entry) && isset($entry['name'], $entry['value'])) {
                $lines[] = sprintf('  --radius-%s: %s;', self::kebab((string) $entry['name']), (string) $entry['value']);
            }
        }

        $lines[] = '}';

        return implode("\n", $lines)."\n";
    }

    /**
     * @param  array<string, mixed>  $brief
     */
    public function toBriefMarkdown(array $brief, string $projectName = ''): string
    {
        $lines = ['# Design brief'.($projectName !== '' ? ' — '.$projectName : ''), ''];

        if (isset($brief['concept'])) {
            $lines[] = '## Concept';
            $lines[] = '';
            $lines[] = (string) $brief['concept'];
            $lines[] = '';
        }

        $sections = is_array($brief['sections'] ?? null) ? $brief['sections'] : [];

        if ($sections !== []) {
            $lines[] = '## Sections';
            $lines[] = '';

            foreach ($sections as $section) {
                if (! is_array($section)) {
                    continue;
                }

                $lines[] = '### '.(string) ($section['name'] ?? 'Section');
                $lines[] = '';

                if (isset($section['purpose'])) {
                    $lines[] = (string) $section['purpose'];
                    $lines[] = '';
                }

                foreach ((array) ($section['copy_points'] ?? []) as $point) {
                    $lines[] = '- '.(string) $point;
                }

                $lines[] = '';
            }
        }

        $typography = is_array($brief['typography'] ?? null) ? $brief['typography'] : [];

        if ($typography !== []) {
            $lines[] = '## Typography';
            $lines[] = '';
            $lines[] = '- Families: '.implode(', ', array_map(strval(...), (array) ($typography['families'] ?? [])));
            $lines[] = '- Scale ratio: '.(string) ($typography['scale_ratio'] ?? '');
            $lines[] = '- Body size: '.(string) ($typography['body_size_px'] ?? '').'px';

            if (isset($typography['notes'])) {
                $lines[] = '- '.(string) $typography['notes'];
            }

            $lines[] = '';
        }

        $palette = is_array($brief['palette'] ?? null) ? $brief['palette'] : [];

        if ($palette !== []) {
            $lines[] = '## Palette';
            $lines[] = '';

            foreach ($palette as $entry) {
                if (is_array($entry)) {
                    $lines[] = sprintf('- **%s** `%s` — %s', (string) ($entry['name'] ?? ''), (string) ($entry['hex'] ?? ''), (string) ($entry['role'] ?? ''));
                }
            }

            $lines[] = '';
        }

        foreach (['spacing' => 'Spacing', 'radius' => 'Radius', 'imagery' => 'Imagery', 'motion' => 'Motion'] as $key => $label) {
            if (! isset($brief[$key])) {
                continue;
            }

            $lines[] = '## '.$label;
            $lines[] = '';

            if (is_array($brief[$key])) {
                foreach ($brief[$key] as $k => $v) {
                    $lines[] = '- **'.(string) $k.'**: '.(is_array($v) ? implode(', ', array_map(strval(...), $v)) : (string) $v);
                }
            } else {
                $lines[] = (string) $brief[$key];
            }

            $lines[] = '';
        }

        $bans = is_array($brief['bans'] ?? null) ? $brief['bans'] : [];

        if ($bans !== []) {
            $lines[] = '## Bans (do not use)';
            $lines[] = '';

            foreach ($bans as $ban) {
                $lines[] = '- '.(string) $ban;
            }

            $lines[] = '';
        }

        return implode("\n", $lines);
    }

    private static function kebab(string $name): string
    {
        $kebab = preg_replace('/[^a-zA-Z0-9]+/', '-', $name) ?? $name;
        $kebab = preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', '-', $kebab) ?? $kebab;

        return strtolower(trim($kebab, '-'));
    }
}
