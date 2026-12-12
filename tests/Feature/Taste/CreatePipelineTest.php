<?php

declare(strict_types=1);

use App\Enums\Taste\AttributeSource;
use App\Enums\Taste\DesignStatus;
use App\Enums\Taste\GenerationKind;
use App\Enums\Taste\GenerationStatus;
use App\Enums\Taste\ProfileStatus;
use App\Enums\Taste\SwipeKind;
use App\Enums\Taste\SwipeVerdict;
use App\Jobs\Taste\RunCreateJob;
use App\Models\Taste\Design;
use App\Models\Taste\DesignAttribute;
use App\Models\Taste\DesignCapture;
use App\Models\Taste\DesignEmbedding;
use App\Models\Taste\EvaluationSession;
use App\Models\Taste\Generation;
use App\Models\Taste\Profile;
use App\Models\Taste\Project;
use App\Models\Taste\Swipe;
use App\Models\User;
use App\Services\Taste\Create\Contracts\GenerationTagger;
use App\Services\Taste\Create\CreateFeedbackService;
use App\Services\Taste\Create\CreateRunService;
use App\Services\Taste\Create\Rendering\DirectionRenderer;
use App\Services\Taste\Create\Rendering\FakeDirectionRenderer;
use App\Services\Taste\Create\TraitFallbackGenerationTagger;
use App\Services\Taste\EvaluateService;
use App\Services\Taste\Evaluation\FeatureSpaceBuilder;
use App\Services\Taste\EvaluationSessionService;
use App\Support\Taste\EmbeddingVector;
use Database\Seeders\TaxonomyV1Seeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use TasteLab\Ai\Decisions\DecisionsRunner;
use TasteLab\Ai\Embeddings\EmbeddingResult;
use TasteLab\Ai\Embeddings\EmbeddingsClient;
use TasteLab\Ai\Fake\FakeDecisionsRunner;
use TasteLab\PreferenceEngine\Model\Posterior;

/**
 * Attribute fixtures per reference: primary traits score high, others low.
 * Feature encodings: choice→distribution, score→value (1..5), tag→value P(yes).
 *
 * @return array<string, array<string, mixed>>
 */
function createTraitFixtures(): array
{
    // trait key => [attribute_key, kind, highValue, lowValue]
    $traits = [
        'type_primary:serif' => ['type_primary', 'choice', 'serif', 'sans'],
        'visual_style:editorial' => ['visual_style', 'choice', 'editorial', 'minimal'],
        'mood_calm' => ['mood_calm', 'tag', 0.92, 0.18],
        'mood_warm' => ['mood_warm', 'tag', 0.92, 0.18],
        'density' => ['density', 'score', 4.8, 2.2],
        'whitespace' => ['whitespace', 'score', 4.8, 2.2],
        'corners' => ['corners', 'score', 4.8, 2.2],
        'saturation' => ['saturation', 'score', 4.6, 2.4],
    ];

    // primaries: two traits per reference for the first four references
    $primaries = [
        'type_primary:serif' => 0,
        'visual_style:editorial' => 0,
        'mood_calm' => 1,
        'mood_warm' => 1,
        'density' => 2,
        'whitespace' => 2,
        'corners' => 3,
        'saturation' => 3,
    ];

    $vectors = [
        [1.0, 0.1, 0.0, 0.0],
        [0.0, 1.0, 0.1, 0.0],
        [0.0, 0.1, 1.0, 0.0],
        [0.0, 0.0, 0.1, 1.0],
        [0.9, 0.2, 0.1, 0.0],
        [0.0, 0.2, 0.9, 0.2],
    ];

    $out = [];

    for ($i = 0; $i < 6; $i++) {
        $attrs = [];

        foreach ($traits as $trait => $def) {
            [$key, $kind, $high, $low] = $def;
            $isPrimary = ($primaries[$trait] ?? -1) === $i;
            $value = $isPrimary ? $high : $low;

            if ($kind === 'choice') {
                $attrs[$key] = [
                    'value' => (string) $value,
                    'distribution' => [(string) $value => 0.88, 'other' => 0.12],
                ];
            } elseif ($kind === 'score') {
                $attrs[$key] = ['value' => (string) $value, 'distribution' => null];
            } else {
                $attrs[$key] = ['value' => (string) $value, 'distribution' => null];
            }
        }

        $out[] = ['attributes' => $attrs, 'vector' => $vectors[$i]];
    }

    return $out;
}

function createBriefPayload(): array
{
    return [
        'concept' => 'A warm editorial monograph site with serif display type and generous whitespace.',
        'sections' => [
            ['name' => 'Hero', 'purpose' => 'Introduce the studio', 'copy_points' => ['Studio headline', 'Short manifesto line']],
            ['name' => 'Work', 'purpose' => 'Show selected projects', 'copy_points' => ['Project list intro']],
        ],
        'typography' => [
            'families' => ['Fraunces', 'Inter'],
            'scale_ratio' => 1.25,
            'body_size_px' => 18,
            'notes' => 'Serif display headlines, sans body.',
        ],
        'palette' => [
            ['name' => 'paper', 'hex' => '#f7f2ea', 'role' => 'background'],
            ['name' => 'ink', 'hex' => '#1d1710', 'role' => 'text'],
            ['name' => 'accent', 'hex' => '#b5502a', 'role' => 'accent'],
        ],
        'spacing' => ['base_px' => 8, 'scale' => [8, 16, 32, 64], 'notes' => 'Generous vertical rhythm.'],
        'radius' => 'rounded small (6px)',
        'imagery' => 'Warm editorial photography with soft daylight.',
        'motion' => 'Quiet fades only; no carousels.',
        'bans' => ['no stat boxes', 'no brutalist black-on-white blocks', 'no pill buttons'],
        'tokens' => [
            'color' => [
                ['name' => 'paper', 'hex' => '#f7f2ea'],
                ['name' => 'ink', 'hex' => '#1d1710'],
                ['name' => 'accent', 'hex' => '#b5502a'],
            ],
            'font_family' => [
                ['name' => 'display', 'stack' => "'Fraunces', serif"],
                ['name' => 'sans', 'stack' => "'Inter', sans-serif"],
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

function createDirectionHtml(): string
{
    return <<<'HTML'
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>Studio Direction</title>
<style>
body { margin: 0; font-family: 'Inter', sans-serif; background: #f7f2ea; color: #1d1710; }
.hero { padding: 96px 64px; }
h1 { font-family: 'Fraunces', serif; font-size: 56px; line-height: 1.05; margin: 0 0 24px; }
.accent { color: #b5502a; }
section { padding: 48px 64px; }
</style>
</head>
<body>
<header class="hero">
<h1>Quiet type, warm paper, work that speaks.</h1>
<p>An independent design studio based in Kyoto, making editorial websites for cultural institutions.</p>
</header>
<section>
<h2>Selected work</h2>
<p>Three recent commissions for museums, publishers and a tea house.</p>
</section>
</body>
</html>
HTML;
}

/**
 * Fake all AI HTTP surfaces. $generatedVector is the embedding returned for
 * the direction fold screenshot (clone-check input).
 */
function fakeCreateHttp(array $generatedVector = [0.2, 0.3, 0.4, 0.5], float $layoutPosition = 0.2): void
{
    config([
        'taste.providers.openrouter.key' => 'or-test-key',
        'taste.providers.openrouter.url' => 'https://openrouter.test/api/v1',
        'taste.providers.meta.key' => 'meta-test-key',
        'taste.providers.meta.url' => 'https://api.meta.test/v1',
        'decisions.api_key' => 'or-test-key',
        'decisions.retries' => 0,
        'decisions.cache.enabled' => false,
    ]);

    Http::fake(function (Request $request) use ($generatedVector, $layoutPosition) {
        $url = $request->url();
        $data = $request->data();

        if (str_contains($url, '/embeddings')) {
            return Http::response([
                'model' => 'google/gemini-embedding-2',
                'data' => [['embedding' => $generatedVector]],
                'usage' => ['prompt_tokens' => 10, 'cost' => 0.000001],
            ], 200);
        }

        // Decisions API request: carries questions.
        if (isset($data['questions']) && is_array($data['questions'])) {
            $answers = [];

            foreach (array_keys($data['questions']) as $name) {
                if ($name === 'layout_similarity') {
                    $peak = (int) round($layoutPosition);
                    $probabilities = $peak >= 3
                        ? ['2' => 0.1, '3' => 0.7, '4' => 0.2]
                        : ['0' => 0.7, '1' => 0.2, '2' => 0.1];
                    $answers[$name] = ['type' => 'score', 'score' => $layoutPosition, 'probabilities' => $probabilities, 'confidence' => 0.8];
                } else {
                    $answers[$name] = ['type' => 'noul', 'noul' => 0.08];
                }
            }

            return Http::response([
                'id' => 'dec-clone',
                'model' => 'typesafe/jev-1.14',
                'answers' => $answers,
                'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 0, 'cost' => 0.00001],
            ], 200);
        }

        $promptText = json_encode($data);

        if (str_contains((string) $promptText, 'Design brief request')) {
            $content = json_encode(createBriefPayload(), JSON_THROW_ON_ERROR);
        } else {
            $content = createDirectionHtml();
        }

        return Http::response([
            'id' => 'chatcmpl-'.uniqid(),
            'model' => 'anthropic/claude-opus-5.5',
            'choices' => [[
                'message' => ['role' => 'assistant', 'content' => $content],
                'finish_reason' => 'stop',
            ]],
            'usage' => ['prompt_tokens' => 900, 'completion_tokens' => 400, 'cost' => 0.01],
        ], 200);
    });
}

function seedCreateContext(): array
{
    $user = User::factory()->create();
    $user->assignRole('designer');

    $project = Project::factory()->for($user, 'owner')->create([
        'name' => 'Kanso Monograph',
        'brief' => 'Editorial agency showcase with serif type and warm paper surfaces.',
    ]);

    $space = app(FeatureSpaceBuilder::class)->build(1);
    $base = Posterior::initial($space);

    $session = EvaluationSession::factory()->concluded()->create([
        'project_id' => $project->id,
        'taxonomy_version' => 1,
        'feature_space_hash' => $space->hash(),
        'posterior' => $base->toArray(),
        'seed' => 777,
    ]);
    $project->update(['active_session_id' => $session->id]);

    Storage::fake('taste');
    $img = imagecreatetruecolor(16, 10);
    imagefill($img, 0, 0, imagecolorallocate($img, 240, 232, 220));
    ob_start();
    imagepng($img);
    $png = (string) ob_get_clean();
    imagedestroy($img);

    $fixtures = createTraitFixtures();
    $designs = [];

    foreach ($fixtures as $i => $fixture) {
        $foldPath = "captures/ref-{$i}-fold.png";
        Storage::disk('taste')->put($foldPath, $png);

        $design = Design::factory()->create([
            'status' => DesignStatus::Published,
            'site_name' => "Reference {$i}",
            'description' => "Reference design {$i}.",
            'headline_summary' => "Reference {$i}",
        ]);
        $capture = DesignCapture::factory()->create([
            'design_id' => $design->id,
            'fold_path' => $foldPath,
            'thumb_path' => $foldPath,
            'measured' => ['m_palette_size' => 4],
            'branding' => ['colors' => [['value' => '#f7f2ea']]],
        ]);
        $design->update(['current_capture_id' => $capture->id]);

        foreach ($fixture['attributes'] as $key => $attr) {
            DesignAttribute::factory()->create([
                'design_id' => $design->id,
                'capture_id' => $capture->id,
                'attribute_key' => $key,
                'value' => $attr['value'],
                'distribution' => $attr['distribution'],
                'taxonomy_version' => 1,
                'source' => AttributeSource::Ai,
            ]);
        }

        DesignEmbedding::query()->create([
            'design_id' => $design->id,
            'capture_id' => $capture->id,
            'kind' => 'image',
            'model' => (string) config('taste.embeddings.model', 'google/gemini-embedding-2'),
            'dims' => 4,
            'vector' => EmbeddingVector::fromArray($fixture['vector'])->toBinary(),
        ]);

        Swipe::factory()->create([
            'session_id' => $session->id,
            'design_id' => $design->id,
            'round' => 0,
            'position' => $i,
            'verdict' => SwipeVerdict::Like,
            'predicted_p' => 0.8,
        ]);

        $designs[] = $design;
    }

    $weights = [
        'type_primary:serif' => 0.95,
        'visual_style:editorial' => 0.9,
        'mood_calm' => 0.85,
        'mood_warm' => 0.8,
        'density' => 0.75,
        'whitespace' => 0.7,
        'corners' => 0.65,
        'saturation' => 0.6,
        'ornament_stat_boxes' => -1.1,
        'visual_style:brutalist' => -1.15,
        'bias' => 0.1,
    ];

    $profile = Profile::factory()->create([
        'project_id' => $project->id,
        'session_id' => $session->id,
        'version' => 1,
        'status' => ProfileStatus::Confirmed,
        'effective_weights' => $weights,
        'pinned_design_ids' => [],
        'excluded_design_ids' => [],
        'confirmed_by' => $user->id,
        'confirmed_at' => now(),
    ]);
    $project->update(['confirmed_profile_id' => $profile->id]);

    return ['user' => $user, 'project' => $project, 'session' => $session, 'profile' => $profile, 'designs' => $designs];
}

beforeEach(function (): void {
    $this->seed(TaxonomyV1Seeder::class);
    $this->app->instance(DirectionRenderer::class, new FakeDirectionRenderer);
});

it('runs a full create run: brief, directions, screenshots, trait map, clone checks', function (): void {
    fakeCreateHttp();
    $ctx = seedCreateContext();

    $this->actingAs($ctx['user'])
        ->post("/admin/taste/projects/{$ctx['project']->id}/create-runs", ['generate_images' => false])
        ->assertRedirect();

    $brief = Generation::query()
        ->where('project_id', $ctx['project']->id)
        ->where('kind', GenerationKind::Brief)
        ->first();

    expect($brief)->not->toBeNull()
        ->and($brief->status)->toBe(GenerationStatus::Completed)
        ->and($brief->reference_ids)->not->toBeEmpty()
        ->and(count($brief->reference_ids))->toBeGreaterThanOrEqual(4);

    $traitMap = $brief->trait_map;
    expect($traitMap['traits'])->toHaveCount(8)
        ->and($traitMap['attribution'])->toBe('intended_influence')
        ->and($traitMap['disliked_traits'])->toContain('ornament_stat_boxes');

    $citations = $traitMap['citations'];
    expect(max($citations))->toBeLessThanOrEqual(2);

    $briefOutput = $brief->output['brief'];
    expect($briefOutput['bans'])->not->toBeEmpty()
        ->and($briefOutput['concept'])->toContain('editorial');

    $directions = Generation::query()
        ->where('parent_id', $brief->id)
        ->orderBy('created_at')->orderBy('id')
        ->get();

    expect($directions)->toHaveCount(2);

    foreach ($directions as $direction) {
        expect($direction->status)->toBe(GenerationStatus::Completed)
            ->and($direction->html_path)->not->toBeNull()
            ->and(Storage::disk('taste')->exists($direction->html_path))->toBeTrue()
            ->and($direction->screenshots['fold'])->not->toBeNull()
            ->and(Storage::disk('taste')->exists($direction->screenshots['fold']))->toBeTrue()
            ->and($direction->clone_check['passed'])->toBeTrue()
            ->and($direction->clone_check['status'])->toBe('passed')
            ->and($direction->trait_map['attribution'])->toBe('intended_influence')
            ->and($direction->output['leaning_traits'])->not->toBeEmpty();
    }
});

it('fails the clone check for a direction that copies a reference, regenerates once, then warns', function (): void {
    // Generated fold embedding identical to reference 0's vector [1, .1, 0, 0] ≈ cosine ~0.995.
    fakeCreateHttp([1.0, 0.1, 0.0, 0.0]);
    $ctx = seedCreateContext();

    $this->actingAs($ctx['user'])
        ->post("/admin/taste/projects/{$ctx['project']->id}/create-runs", ['generate_images' => false])
        ->assertRedirect();

    $direction = Generation::query()
        ->where('kind', GenerationKind::Direction)
        ->whereNotNull('clone_check')
        ->first();

    expect($direction)->not->toBeNull()
        ->and($direction->status)->toBe(GenerationStatus::Completed)
        ->and($direction->clone_check['passed'])->toBeFalse()
        ->and($direction->clone_check['regenerated'])->toBeTrue()
        ->and($direction->clone_check['warnings'])->not->toBeEmpty();
});

it('queues create runs only for users with taste.create.run', function (): void {
    Queue::fake();
    $ctx = seedCreateContext();

    $viewer = User::factory()->create();
    $viewer->assignRole('viewer');

    $this->actingAs($viewer)
        ->post("/admin/taste/projects/{$ctx['project']->id}/create-runs")
        ->assertForbidden();

    $this->actingAs($ctx['user'])
        ->post("/admin/taste/projects/{$ctx['project']->id}/create-runs", ['generate_images' => true])
        ->assertRedirect();

    Queue::assertPushed(RunCreateJob::class);
});

it('records generation votes as generation-round swipes updating the posterior', function (): void {
    fakeCreateHttp();
    $this->app->instance(GenerationTagger::class, app(TraitFallbackGenerationTagger::class));
    $ctx = seedCreateContext();

    $this->actingAs($ctx['user'])
        ->post("/admin/taste/projects/{$ctx['project']->id}/create-runs", ['generate_images' => false])
        ->assertRedirect();

    $direction = Generation::query()->where('kind', GenerationKind::Direction)->first();
    $before = $ctx['session']->fresh()->posterior;

    $this->actingAs($ctx['user'])
        ->post("/admin/taste/projects/{$ctx['project']->id}/generations/{$direction->id}/vote", ['verdict' => 'like'])
        ->assertRedirect();

    $swipe = Swipe::query()->where('generation_id', $direction->id)->first();

    expect($swipe)->not->toBeNull()
        ->and($swipe->kind)->toBe(SwipeKind::Generation)
        ->and($swipe->round)->toBeGreaterThanOrEqual(0)
        ->and($swipe->evidence_sequence)->not->toBeNull()
        ->and($swipe->feature_vector)->not->toBeNull()
        ->and($swipe->session_id)->toBe($ctx['session']->id)
        ->and($swipe->verdict)->toBe(SwipeVerdict::Like)
        ->and($ctx['session']->fresh()->posterior)->not->toBe($before)
        // The confirmed profile Create reads is untouched; feedback
        // materializes a draft revision that needs review/confirmation.
        ->and($ctx['profile']->fresh()->status)->toBe(ProfileStatus::Confirmed)
        ->and(Profile::query()->where('session_id', $ctx['session']->id)->where('status', ProfileStatus::Draft)->exists())->toBeTrue();
});

it('exports tokens JSON/CSS, brief markdown and a direction ZIP', function (): void {
    fakeCreateHttp();
    $ctx = seedCreateContext();

    $this->actingAs($ctx['user'])
        ->post("/admin/taste/projects/{$ctx['project']->id}/create-runs", ['generate_images' => false])
        ->assertRedirect();

    $brief = Generation::query()->where('kind', GenerationKind::Brief)->first();
    $direction = Generation::query()->where('kind', GenerationKind::Direction)->first();

    $this->actingAs($ctx['user'])
        ->get("/admin/taste/projects/{$ctx['project']->id}/generations/{$brief->id}/tokens.json")
        ->assertOk()
        ->assertJsonPath('color.paper.$value', '#f7f2ea');

    $css = $this->actingAs($ctx['user'])
        ->get("/admin/taste/projects/{$ctx['project']->id}/generations/{$brief->id}/tokens.css")
        ->assertOk()
        ->assertHeader('Content-Type', 'text/css; charset=utf-8');
    expect($css->getContent())->toContain('--color-paper: #f7f2ea;');

    $this->actingAs($ctx['user'])
        ->get("/admin/taste/projects/{$ctx['project']->id}/generations/{$brief->id}/brief.md")
        ->assertOk()
        ->assertSee('no stat boxes', false);

    $zip = $this->actingAs($ctx['user'])
        ->get("/admin/taste/projects/{$ctx['project']->id}/generations/{$direction->id}/export.zip")
        ->assertOk();
    expect($zip->headers->get('Content-Type'))->toContain('application/zip');
});

it('binds generation feedback to its originating session with a stored feature vector and reviewed draft', function () {
    fakeCreateHttp();
    $this->app->instance(GenerationTagger::class, app(TraitFallbackGenerationTagger::class));
    $ctx = seedCreateContext();

    $this->actingAs($ctx['user'])
        ->post("/admin/taste/projects/{$ctx['project']->id}/create-runs", ['generate_images' => false])
        ->assertRedirect();

    $directions = Generation::query()->where('kind', GenerationKind::Direction)->get();
    expect($directions)->toHaveCount(2);

    // Real sessions carry an immutable initial prior (the factory session predates it).
    $ctx['session']->update(['initial_posterior' => $ctx['session']->posterior]);

    $service = app(CreateFeedbackService::class);
    $swipe = $service->record($directions[0], SwipeVerdict::Like);

    expect($swipe->kind)->toBe(SwipeKind::Generation)
        ->and($swipe->round)->toBeGreaterThanOrEqual(0)
        ->and($swipe->session_id)->toBe($ctx['session']->id)
        ->and($swipe->feature_vector)->toBeArray()
        ->and($swipe->evidence_sequence)->toBeGreaterThan(Swipe::query()->where('session_id', $ctx['session']->id)->where('kind', 'swipe')->max('evidence_sequence') ?? 0);

    // Idempotent: a second vote on the same generation returns the same row.
    $again = $service->record($directions[0], SwipeVerdict::Dislike);
    expect($again->id)->toBe($swipe->id)
        ->and(Swipe::query()->where('generation_id', $directions[0]->id)->count())->toBe(1);

    // Replay counts the generation observation exactly once and matches
    // the live refitted posterior.
    $live = $ctx['session']->fresh()->posterior;
    $replayed = app(EvaluateService::class)->replay($ctx['session']->fresh(), persist: false);
    foreach ($live['means'] as $i => $mean) {
        expect($replayed->means[$i])->toEqualWithDelta($mean, 1e-4);
    }

    // Confirmed profile (what Create reads) untouched; a draft revision exists.
    expect($ctx['profile']->fresh()->status)->toBe(ProfileStatus::Confirmed)
        ->and(Profile::query()->where('session_id', $ctx['session']->id)->where('status', ProfileStatus::Draft)->exists())->toBeTrue();

    // After a reset archives the originating session, a delayed vote is
    // rejected and never lands on the successor session.
    $newSession = app(EvaluationSessionService::class)->reset($ctx['project']->fresh(), $ctx['user'], $ctx['user']);
    expect(fn () => $service->record($directions[1], SwipeVerdict::Like))
        ->toThrow(RuntimeException::class);
    expect(Swipe::query()->where('session_id', $newSession->id)->where('kind', 'generation')->count())->toBe(0);
});

it('flags strong layout resemblance at zero-based position 3 against the 1-5 threshold', function (): void {
    fakeCreateHttp(layoutPosition: 3.0);
    $ctx = seedCreateContext();

    $this->actingAs($ctx['user'])
        ->post("/admin/taste/projects/{$ctx['project']->id}/create-runs", ['generate_images' => false])
        ->assertRedirect();

    $direction = Generation::query()->where('kind', GenerationKind::Direction)->first();

    expect($direction)->not->toBeNull()
        ->and($direction->clone_check['status'])->toBe('flagged')
        ->and($direction->clone_check['passed'])->toBeFalse()
        ->and($direction->clone_check['nearest_references'][0]['layout_similarity'])->toBe(4)
        ->and($direction->clone_check['regenerated'])->toBeTrue();

    $this->actingAs($ctx['user'])
        ->get("/admin/taste/projects/{$ctx['project']->id}/generations/{$direction->id}/export.zip")
        ->assertForbidden();
});

it('marks missing reference embeddings incomplete and blocks ZIP until a reviewer approves', function (): void {
    fakeCreateHttp();
    $ctx = seedCreateContext();
    DesignEmbedding::query()->delete();

    $this->actingAs($ctx['user'])
        ->post("/admin/taste/projects/{$ctx['project']->id}/create-runs", ['generate_images' => false])
        ->assertRedirect();

    $direction = Generation::query()->where('kind', GenerationKind::Direction)->first();

    expect($direction)->not->toBeNull()
        ->and($direction->clone_check['status'])->toBe('incomplete')
        ->and($direction->clone_check['passed'])->toBeFalse()
        ->and($direction->clone_check['expected_comparisons'])->toBeGreaterThan($direction->clone_check['completed_comparisons'])
        ->and($direction->clone_check['checks']['reference_embeddings']['completed'])->toBe(0);

    $this->actingAs($ctx['user'])
        ->get("/admin/taste/projects/{$ctx['project']->id}/generations/{$direction->id}/export.zip")
        ->assertForbidden();

    $this->actingAs($ctx['user'])
        ->postJson("/admin/taste/projects/{$ctx['project']->id}/generations/{$direction->id}/clone-review", [
            'decision' => 'rejected',
            'note' => 'Looks too close to a reference; needs a human look.',
        ])
        ->assertOk();

    $this->actingAs($ctx['user'])
        ->get("/admin/taste/projects/{$ctx['project']->id}/generations/{$direction->id}/export.zip")
        ->assertForbidden();

    $this->actingAs($ctx['user'])
        ->postJson("/admin/taste/projects/{$ctx['project']->id}/generations/{$direction->id}/clone-review", [
            'decision' => 'approved',
            'note' => 'Reviewed against the named references; differences are clear.',
        ])
        ->assertOk()
        ->assertJsonPath('review.reviewer_id', $ctx['user']->id)
        ->assertJsonPath('review.decision', 'approved');

    $review = $direction->fresh()->clone_check['review'];
    expect($review['reviewed_at'])->not->toBeEmpty()
        ->and($review['note'])->toContain('Reviewed against');

    $this->actingAs($ctx['user'])
        ->get("/admin/taste/projects/{$ctx['project']->id}/generations/{$direction->id}/export.zip")
        ->assertOk();

    $this->actingAs($ctx['user'])
        ->postJson("/admin/taste/projects/{$ctx['project']->id}/generations/{$direction->id}/clone-review", [
            'decision' => 'rejected',
            'note' => 'On reflection this still reads as a copy.',
        ])
        ->assertOk();

    $this->actingAs($ctx['user'])
        ->get("/admin/taste/projects/{$ctx['project']->id}/generations/{$direction->id}/export.zip")
        ->assertForbidden();
});

it('marks synthetic Decisions answers incomplete instead of passed', function (): void {
    fakeCreateHttp();
    $this->app->instance(DecisionsRunner::class, new FakeDecisionsRunner);
    $ctx = seedCreateContext();

    $this->actingAs($ctx['user'])
        ->post("/admin/taste/projects/{$ctx['project']->id}/create-runs", ['generate_images' => false])
        ->assertRedirect();

    $direction = Generation::query()->where('kind', GenerationKind::Direction)->first();

    expect($direction)->not->toBeNull()
        ->and($direction->clone_check['status'])->toBe('incomplete')
        ->and($direction->clone_check['passed'])->toBeFalse()
        ->and($direction->clone_check['checks']['decisions']['uncalibrated'])->toBeGreaterThan(0)
        ->and($direction->clone_check['nearest_references'][0]['source'])->toBe('synthetic');

    $this->actingAs($ctx['user'])
        ->get("/admin/taste/projects/{$ctx['project']->id}/generations/{$direction->id}/export.zip")
        ->assertForbidden();
});

it('records a failed clone status when the fold cannot be embedded', function (): void {
    fakeCreateHttp();
    $this->app->instance(EmbeddingsClient::class, new class extends EmbeddingsClient
    {
        public function __construct() {}

        public function embedImage(string $image, string $task = 'embed_image', ?Model $related = null, ?string $projectId = null, ?string $scope = null, ?int $timeout = null): EmbeddingResult
        {
            throw new RuntimeException('embedding unavailable');
        }
    });
    $ctx = seedCreateContext();

    $this->actingAs($ctx['user'])
        ->post("/admin/taste/projects/{$ctx['project']->id}/create-runs", ['generate_images' => false])
        ->assertRedirect();

    $direction = Generation::query()->where('kind', GenerationKind::Direction)->first();

    expect($direction)->not->toBeNull()
        ->and($direction->clone_check['status'])->toBe('failed')
        ->and($direction->clone_check['passed'])->toBeFalse();

    $this->actingAs($ctx['user'])
        ->get("/admin/taste/projects/{$ctx['project']->id}/generations/{$direction->id}/export.zip")
        ->assertForbidden();
});

it('serves preview HTML only when sanitized and with strict sandbox headers', function (): void {
    fakeCreateHttp();
    $ctx = seedCreateContext();

    $this->actingAs($ctx['user'])
        ->post("/admin/taste/projects/{$ctx['project']->id}/create-runs", ['generate_images' => false])
        ->assertRedirect();

    $direction = Generation::query()->where('kind', GenerationKind::Direction)->first();

    $preview = $this->actingAs($ctx['user'])
        ->get("/admin/taste/projects/{$ctx['project']->id}/generations/{$direction->id}/html")
        ->assertOk();

    expect($preview->headers->get('Content-Security-Policy'))->toContain("default-src 'none'")
        ->and($preview->headers->get('Content-Security-Policy'))->toContain('sandbox')
        ->and($preview->headers->get('X-Content-Type-Options'))->toBe('nosniff');

    Storage::disk('taste')->put($direction->html_path, '<!DOCTYPE html><html><head><style>body{}</style><script>alert(1)</script></head><body onclick="alert(1)"><h1>Hi</h1></body></html>');

    $this->actingAs($ctx['user'])
        ->get("/admin/taste/projects/{$ctx['project']->id}/generations/{$direction->id}/html")
        ->assertStatus(422);

    $this->actingAs($ctx['user'])
        ->get("/admin/taste/projects/{$ctx['project']->id}/generations/{$direction->id}/export.zip")
        ->assertStatus(422);
});

it('creates one idempotent pending run for duplicate submits and polls it by id', function (): void {
    Queue::fake();
    $ctx = seedCreateContext();

    $first = $this->actingAs($ctx['user'])
        ->postJson("/admin/taste/projects/{$ctx['project']->id}/create-runs", ['generate_images' => false])
        ->assertAccepted();
    $firstId = $first->json('id');

    $second = $this->actingAs($ctx['user'])
        ->postJson("/admin/taste/projects/{$ctx['project']->id}/create-runs", ['generate_images' => false])
        ->assertAccepted();

    expect($second->json('id'))->toBe($firstId)
        ->and(Generation::query()->where('kind', GenerationKind::Brief)->count())->toBe(1)
        ->and(Generation::query()->where('kind', GenerationKind::Brief)->first()->status)->toBe(GenerationStatus::Pending)
        ->and(count(Queue::pushedJobs()[RunCreateJob::class] ?? []))->toBe(1);

    $this->actingAs($ctx['user'])
        ->getJson("/admin/taste/projects/{$ctx['project']->id}/create-runs/{$firstId}/status")
        ->assertOk()
        ->assertJsonPath('id', $firstId)
        ->assertJsonPath('status', 'pending');

    $this->actingAs($ctx['user'])
        ->getJson("/admin/taste/projects/{$ctx['project']->id}/create/status?run_id={$firstId}")
        ->assertOk()
        ->assertJsonPath('run_id', $firstId);

    // Once terminal, a new intentional submit creates a fresh run.
    Generation::query()->whereKey($firstId)->update(['status' => GenerationStatus::Completed->value]);

    $third = $this->actingAs($ctx['user'])
        ->postJson("/admin/taste/projects/{$ctx['project']->id}/create-runs", ['generate_images' => false])
        ->assertAccepted();

    expect($third->json('id'))->not->toBe($firstId)
        ->and(count(Queue::pushedJobs()[RunCreateJob::class] ?? []))->toBe(2);
});

it('runs Create on the dedicated queue with a lease longer than the job timeout and only once per run', function (): void {
    fakeCreateHttp();
    $ctx = seedCreateContext();

    [$run] = app(CreateRunService::class)->createPendingRun($ctx['project'], $ctx['profile'], (int) $ctx['user']->id, []);

    $job = new RunCreateJob($ctx['project']->id, $ctx['profile']->id, [], $run->id);
    $job->handle(app(CreateRunService::class));

    // Duplicate dispatch for the same run is a no-op after completion.
    $job->handle(app(CreateRunService::class));

    expect($job->queue)->toBe('create')
        ->and($job->connection)->toBe('create')
        ->and((int) config('queue.connections.create.retry_after'))->toBeGreaterThan($job->timeout)
        ->and(Generation::query()->where('kind', GenerationKind::Brief)->count())->toBe(1)
        ->and(Generation::query()->where('kind', GenerationKind::Direction)->count())->toBe(2)
        ->and($run->fresh()->status)->toBe(GenerationStatus::Completed);
});

it('keeps image generation off until explicitly enabled', function (): void {
    Queue::fake();
    config(['taste.create.images_enabled' => false]);
    $ctx = seedCreateContext();

    $this->actingAs($ctx['user'])
        ->postJson("/admin/taste/projects/{$ctx['project']->id}/create-runs", ['generate_images' => true])
        ->assertAccepted();

    $pushed = Queue::pushedJobs()[RunCreateJob::class] ?? [];
    expect($pushed)->toHaveCount(1);

    Queue::assertPushed(RunCreateJob::class, static fn (RunCreateJob $job): bool => ($job->options['generate_images'] ?? null) === false);
});

it('sweeps stale pending and processing runs as interrupted', function (): void {
    Queue::fake();
    $ctx = seedCreateContext();

    $response = $this->actingAs($ctx['user'])
        ->postJson("/admin/taste/projects/{$ctx['project']->id}/create-runs", ['generate_images' => false])
        ->assertAccepted();
    $runId = $response->json('id');

    DB::table('taste_generations')->where('id', $runId)->update([
        'status' => GenerationStatus::Processing->value,
        'updated_at' => now()->subDays(2)->toDateTimeString(),
    ]);

    $this->artisan('taste:create:sweep-interrupted')->assertExitCode(0);

    $swept = Generation::query()->find($runId);
    expect($swept->status)->toBe(GenerationStatus::Failed)
        ->and($swept->error)->toContain('failed: interrupted');

    // The freed key allows a fresh run, which a second sweep leaves alone.
    $fresh = $this->actingAs($ctx['user'])
        ->postJson("/admin/taste/projects/{$ctx['project']->id}/create-runs", ['generate_images' => false])
        ->assertAccepted();

    $this->artisan('taste:create:sweep-interrupted')->assertExitCode(0);

    expect($fresh->json('id'))->not->toBe($runId)
        ->and(Generation::query()->find($fresh->json('id'))->status)->toBe(GenerationStatus::Pending);
});

it('fails fast when the taste disk is not local', function (): void {
    $ctx = seedCreateContext();
    config(['filesystems.disks.taste.driver' => 's3']);

    expect(fn (): Generation => app(CreateRunService::class)->run($ctx['project'], $ctx['profile'], []))
        ->toThrow(RuntimeException::class, 'local-only');

    expect(Generation::query()->where('kind', GenerationKind::Brief)->count())->toBe(0);
});
