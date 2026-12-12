<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use TasteLab\Ai\Decisions\DecisionsRunner;
use TasteLab\Ai\Embeddings\EmbeddingsClient;
use TasteLab\Ai\Fake\FakeDecisionsRunner;
use TasteLab\Ai\Fake\FakeEmbeddingsClient;
use TasteLab\Ai\Fake\FakeTierClient;
use TasteLab\Ai\TasteAiServiceProvider;
use TasteLab\Ai\Tiers\TierClient;
use TasteLab\Decisions\Facades\Decisions;

it('binds the real clients by default', function (): void {
    expect(app(TierClient::class))->toBeInstanceOf(TierClient::class)
        ->and(app(TierClient::class))->not->toBeInstanceOf(FakeTierClient::class)
        ->and(app(DecisionsRunner::class))->not->toBeInstanceOf(FakeDecisionsRunner::class)
        ->and(app(EmbeddingsClient::class))->not->toBeInstanceOf(FakeEmbeddingsClient::class);
});

it('binds fake clients when taste.fake_ai is enabled', function (): void {
    config(['taste.fake_ai' => true]);

    expect(app(TierClient::class))->toBeInstanceOf(FakeTierClient::class)
        ->and(app(DecisionsRunner::class))->toBeInstanceOf(FakeDecisionsRunner::class)
        ->and(app(EmbeddingsClient::class))->toBeInstanceOf(FakeEmbeddingsClient::class);
});

it('refuses fake AI in production', function (): void {
    config(['taste.fake_ai' => true]);
    app()->detectEnvironment(static fn (): string => 'production');

    $provider = new TasteAiServiceProvider(app());

    expect(fn () => $provider->boot())
        ->toThrow(RuntimeException::class, 'TASTE_FAKE_AI is enabled in production');
});

it('shares the demo-mode flag with Inertia when fake AI is on', function (): void {
    config(['taste.fake_ai' => true]);

    $user = User::factory()->create();
    $user->assignRole('admin');

    $this->actingAs($user)
        ->get('/admin/taste/projects')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('tasteFakeAi', true));
});

it('returns plausible deterministic descriptions from the fake tier', function (): void {
    $tiers = new FakeTierClient;

    $schema = static fn (JsonSchema $schema): array => [
        'headline_summary' => $schema->string()->required(),
        'description' => $schema->string()->required(),
    ];

    $first = $tiers->runStructured('cheap', 'describe', 'Inspect the screenshots.', $schema);
    $second = $tiers->runStructured('cheap', 'describe', 'Inspect the screenshots.', $schema);

    expect($first->structured['headline_summary'] ?? '')->not->toBe('')
        ->and(str_word_count((string) ($first->structured['description'] ?? '')))->toBeGreaterThanOrEqual(15)
        ->and($first->structured)->toBe($second->structured)
        ->and($first->model)->toBe(FakeTierClient::MODEL)
        ->and($first->costUsd)->toBe(0.0);
});

it('generates a grounded demo profile from the exporter payload', function (): void {
    $tiers = new FakeTierClient;

    $payload = [
        'project' => ['name' => 'Demo Project', 'brief' => 'Editorial site'],
        'exporter' => [
            'likes' => [
                ['attribute' => 'type_primary', 'value' => 'serif', 'strength' => 0.8, 'confidence' => 0.91],
            ],
            'dislikes' => [
                ['attribute' => 'visual_style', 'value' => 'brutalist', 'strength' => 0.7, 'confidence' => 0.88],
            ],
            'neutral' => [
                ['attribute' => 'corners', 'note' => 'Does not matter'],
            ],
            'unclear' => [
                ['attribute' => 'density', 'note' => 'Mixed signals'],
            ],
        ],
        'valid_evidence_design_ids' => ['like' => ['design-like-1'], 'dislike' => ['design-dislike-1']],
        'mixed_taste' => false,
    ];

    $prompt = "Generate the grounded Taste Profile JSON from this evaluation session data:\n\n".json_encode($payload, JSON_PRETTY_PRINT);

    $schema = static fn (JsonSchema $schema): array => [
        'summary' => $schema->string()->required(),
    ];

    $response = $tiers->runStructured('profile', 'profile_write', $prompt, $schema);
    $structured = $response->structured ?? [];

    expect($structured['likes'][0]['attribute'] ?? null)->toBe('type_primary')
        ->and($structured['likes'][0]['value'] ?? null)->toBe('serif')
        ->and($structured['likes'][0]['evidence'] ?? null)->toBe(['design-like-1'])
        ->and($structured['dislikes'][0]['value'] ?? null)->toBe('brutalist')
        ->and($structured['neutral'][0]['attribute'] ?? null)->toBe('corners')
        ->and($structured['unclear'][0]['attribute'] ?? null)->toBe('density')
        ->and($structured['narrative_md'] ?? '')->toContain('serif')
        ->and($structured['summary'] ?? '')->toContain('Demo Project');
});

it('generates direction HTML and PNG images offline', function (): void {
    $tiers = new FakeTierClient;

    $brief = [
        'concept' => 'Warm editorial laboratory site.',
        'palette' => [
            ['name' => 'paper', 'hex' => '#f7f2ea', 'role' => 'background'],
            ['name' => 'ink', 'hex' => '#1d1710', 'role' => 'text'],
            ['name' => 'accent', 'hex' => '#b5502a', 'role' => 'accent'],
        ],
        'typography' => ['families' => ['Fraunces', 'Inter']],
        'sections' => [
            ['name' => 'Hero', 'purpose' => 'Introduce the laboratory', 'copy_points' => ['A clear headline']],
        ],
    ];

    $prompt = "Page direction request (direction #1):\n".json_encode([
        'direction_index' => 1,
        'leaning_traits' => ['type_primary:serif'],
        'brief' => $brief,
    ])."\n\nLean explicitly on these traits: type_primary:serif.";

    $response = $tiers->run('create', 'create_direction', $prompt);

    expect($response->text)->toContain('<!DOCTYPE html>')
        ->and($response->text)->toContain('<style>')
        ->and($response->text)->not->toContain('<script')
        ->and($response->text)->not->toContain('Lorem ipsum');

    $image = $tiers->generateImage('create_image', 'hero image');
    $bytes = $image->images?->first()?->content() ?? '';

    expect($bytes)->toStartWith("\x89PNG")
        ->and($image->images?->first()?->mime())->toBe('image/png');
});

it('uses readable taxonomy labels and a contrast-safe palette in demo directions', function (): void {
    $tiers = new FakeTierClient;

    $briefSchema = static fn (JsonSchema $schema): array => [
        'concept' => $schema->string()->required(),
    ];

    $briefPrompt = "Design brief request:\n".json_encode([
        'project' => ['name' => 'Demo Project'],
        'trait_map' => [
            'type_primary:mixed' => ['reference_id' => 'ref-a', 'score' => 0.9],
            'imagery:3d_render' => ['reference_id' => 'ref-b', 'score' => 0.8],
            'density' => ['reference_id' => 'ref-a', 'score' => 0.7],
            'bias' => ['reference_id' => 'ref-b', 'score' => 0.6],
        ],
        'disliked_traits' => ['corners'],
        'references' => [
            ['branding' => ['colors' => [['value' => '#18181b']]]],
            ['branding' => ['colors' => [['value' => '#27272a']]]],
        ],
    ], JSON_PRETTY_PRINT);

    $brief = $tiers->runStructured('create', 'create_brief', $briefPrompt, $briefSchema)->structured ?? [];

    expect($brief['palette'][0]['hex'] ?? null)->toBe('#f7f2ea')
        ->and($brief['concept'] ?? '')->toContain('Primary typography: Mixed')
        ->and($brief['concept'] ?? '')->not->toContain('Density density')
        ->and($brief['concept'] ?? '')->not->toContain('bias bias');

    $directionPrompt = "Page direction request (direction #1):\n".json_encode([
        'direction_index' => 1,
        'leaning_traits' => ['type_primary:mixed', 'imagery:3d_render', 'density', 'bias', '_bias'],
        'brief' => [
            'concept' => (string) ($brief['concept'] ?? 'Demo concept.'),
            'palette' => $brief['palette'] ?? [],
            'typography' => ['families' => ['Fraunces', 'Inter']],
            'sections' => [['name' => 'Hero', 'purpose' => 'Introduce the offer', 'copy_points' => ['A clear headline']]],
        ],
    ])."\n\nLean explicitly on these traits.";

    $html = $tiers->run('create', 'create_direction', $directionPrompt)->text;

    expect($html)->toContain('Leans on: Primary typography: Mixed, Primary imagery: 3D / render, Visual density.')
        ->and($html)->not->toContain('Density density')
        ->and($html)->not->toContain('bias bias')
        ->and($html)->toContain('background:#f7f2ea');
});

it('answers decisions coherently: visual style, quality gate and clone check', function (): void {
    $runner = new FakeDecisionsRunner;

    $styles = ['minimal', 'editorial', 'brutalist', 'luxury'];
    $builder = Decisions::state('A calm editorial site with serif headlines.')
        ->choice('visual_style', 'Pick the visual style', array_fill_keys($styles, 'criterion'));
    foreach ($styles as $style) {
        $builder->noul("visual_style_is_{$style}", "Is it {$style}?", 'yes', 'no');
    }

    $result = $runner->send($builder, task: 'tag');
    $chosen = $result->response->choice('visual_style')->choice;

    expect($result->response->noul("visual_style_is_{$chosen}")->probability)
        ->toBeGreaterThan(0.8);
    foreach ($styles as $style) {
        if ($style !== $chosen) {
            expect($result->response->noul("visual_style_is_{$style}")->probability)->toBeLessThan(0.5);
        }
    }

    $gateBuilder = Decisions::state('Screenshot');
    $gateBuilder->noul('is_finished_site', 'Finished?', 'yes', 'no')
        ->noul('obstructed', 'Obstructed?', 'yes', 'no')
        ->noul('is_high_quality', 'High quality?', 'yes', 'no')
        ->noul('is_near_copy', 'Near copy?', 'yes', 'no')
        ->score('layout_similarity', 'Similarity?', ['1 different', '2', '3', '4', '5 identical']);

    $gate = $runner->send($gateBuilder, task: 'quality_gate')->response;

    expect($gate->noul('is_finished_site')->probability)->toBeGreaterThanOrEqual(0.85)
        ->and($gate->noul('obstructed')->probability)->toBeLessThanOrEqual(0.30)
        ->and($gate->noul('is_high_quality')->probability)->toBeGreaterThanOrEqual(0.60)
        ->and($gate->noul('is_near_copy')->probability)->toBeLessThan(0.5)
        ->and($gate->score('layout_similarity')->nearestLevel())->toBeLessThan(4);
});

it('reacts to comment keywords in the fake decisions runner', function (): void {
    $runner = new FakeDecisionsRunner;

    $builder = Decisions::state(['comment' => 'Love the serif typography and warm colours', 'verdict' => 'like'])
        ->choice('group_type', 'What does the comment say about type?', [
            'praises' => 'praises', 'criticizes' => 'criticizes', 'not_mentioned' => 'not mentioned',
        ])
        ->choice('group_layout', 'What does the comment say about layout?', [
            'praises' => 'praises', 'criticizes' => 'criticizes', 'not_mentioned' => 'not mentioned',
        ])
        ->noul('is_actionable_feedback', 'Actionable?', 'yes', 'no');

    $response = $runner->send($builder, task: 'comment_parse')->response;

    expect($response->choice('group_type')->choice)->toBe('praises')
        ->and($response->choice('group_layout')->choice)->toBe('not_mentioned')
        ->and($response->noul('is_actionable_feedback')->isYes())->toBeTrue();
});

it('embeds deterministically with the configured model name', function (): void {
    $client = new FakeEmbeddingsClient;

    $a = $client->embedText('Warm editorial serif layout');
    $b = $client->embedText('Warm editorial serif layout');
    $c = $client->embedText('Dark brutalist dense grid');

    expect($a->vector)->toBe($b->vector)
        ->and($a->vector)->not->toBe($c->vector)
        ->and($a->model)->toBe((string) config('taste.embeddings.model'))
        ->and($a->dims)->toBe((int) config('taste.demo.embedding_dims', 32));

    $norm = 0.0;
    foreach ($a->vector as $value) {
        $norm += $value * $value;
    }

    expect(round(sqrt($norm), 4))->toBe(1.0);
});
