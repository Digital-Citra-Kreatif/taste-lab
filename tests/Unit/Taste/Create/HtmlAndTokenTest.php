<?php

declare(strict_types=1);

use App\Services\Taste\Create\HtmlDirectionValidator;
use App\Services\Taste\Create\TokenExporter;

it('accepts a self-contained direction with inline CSS only', function (): void {
    $html = "<!DOCTYPE html><html><head><style>body{margin:0;font-family:'Inter',sans-serif}</style></head><body><h1>Real copy headline</h1></body></html>";

    expect(app(HtmlDirectionValidator::class)->validate($html))->toBe([]);
});

it('rejects remote font stylesheets as external resource loads', function (): void {
    $html = '<!DOCTYPE html><html><head><link href="https://fonts.googleapis.com/css2?family=Inter" rel="stylesheet"><style>body{margin:0}</style></head><body><h1>Real copy headline</h1></body></html>';

    expect(app(HtmlDirectionValidator::class)->validate($html))->not->toBe([]);
});

it('rejects scripts, external assets and lorem ipsum', function (): void {
    $validator = app(HtmlDirectionValidator::class);

    expect($validator->validate('<html><head><style>x{}</style><script src="https://evil.test/x.js"></script></head><body>lorem ipsum</body></html>'))
        ->not->toBe([]);
    expect($validator->validate('<html><head><style>x{}</style><link href="https://cdn.test/a.css" rel="stylesheet"></head><body>Hi</body></html>'))
        ->not->toBe([]);
    expect($validator->validate('<html><body>No inline CSS</body></html>'))->not->toBe([]);
    expect($validator->validate(''))->not->toBe([]);
});

it('exports W3C tokens JSON, CSS custom properties and brief markdown', function (): void {
    $brief = [
        'concept' => 'Warm editorial.',
        'sections' => [['name' => 'Hero', 'purpose' => 'Hook', 'copy_points' => ['Headline']]],
        'typography' => ['families' => ['Fraunces'], 'scale_ratio' => 1.25, 'body_size_px' => 18, 'notes' => 'Serif display.'],
        'palette' => [['name' => 'ink', 'hex' => '#1a1512', 'role' => 'text']],
        'spacing' => ['base_px' => 8, 'scale' => [8, 16], 'notes' => '4pt grid.'],
        'radius' => '6px',
        'imagery' => 'Warm photography',
        'motion' => 'Subtle fades',
        'bans' => ['no pill buttons'],
        'tokens' => [
            'color' => [['name' => 'ink', 'hex' => '#1a1512']],
            'font_family' => [['name' => 'display', 'stack' => "'Fraunces', serif"]],
            'font_size' => [['name' => 'body', 'value_px' => 18]],
            'spacing' => [['name' => 'md', 'value_px' => 16]],
            'border_radius' => [['name' => 'card', 'value' => '6px']],
        ],
    ];

    $exporter = app(TokenExporter::class);
    $json = $exporter->toW3cJson($brief);

    expect($json['color']['ink']['$value'])->toBe('#1a1512')
        ->and($json['color']['ink']['$type'])->toBe('color')
        ->and($json['fontSize']['body']['$value'])->toBe('18px');

    $css = $exporter->toCss($brief);

    expect($css)->toContain('--color-ink: #1a1512;')
        ->and($css)->toContain('--spacing-md: 16px;')
        ->and($css)->toContain(':root {');

    $md = $exporter->toBriefMarkdown($brief, 'Acme');

    expect($md)->toContain('# Design brief — Acme')
        ->and($md)->toContain('no pill buttons')
        ->and($md)->toContain('Warm editorial.');
});
