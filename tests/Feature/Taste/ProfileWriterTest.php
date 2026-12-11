<?php

declare(strict_types=1);

use App\Enums\Taste\AttributeSource;
use App\Enums\Taste\DesignStatus;
use App\Enums\Taste\ProfileStatus;
use App\Enums\Taste\SessionStartMode;
use App\Enums\Taste\SwipeVerdict;
use App\Events\Taste\SessionConcluded;
use App\Jobs\Taste\GenerateProfileJob;
use App\Models\Taste\Design;
use App\Models\Taste\DesignAttribute;
use App\Models\Taste\DesignCapture;
use App\Models\Taste\DesignEmbedding;
use App\Models\Taste\EvaluationSession;
use App\Models\Taste\Profile;
use App\Models\Taste\Project;
use App\Models\Taste\Swipe;
use App\Models\User;
use App\Services\Taste\Evaluation\FeatureSpaceBuilder;
use App\Services\Taste\EvaluationSessionService;
use App\Services\Taste\Profile\ProfileWriterService;
use App\Support\Taste\EmbeddingVector;
use Database\Seeders\TaxonomyV1Seeder;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use TasteLab\Ai\Models\AiCall;
use TasteLab\PreferenceEngine\Feature\FeatureSpace;
use TasteLab\PreferenceEngine\Model\Posterior;

function encodeProfileModelResponse(array $payload, string $model = 'anthropic/claude-sonnet-5.5', float $cost = 0.012): array
{
    return [
        'id' => 'chatcmpl-'.uniqid(),
        'model' => $model,
        'choices' => [[
            'message' => [
                'role' => 'assistant',
                'content' => json_encode($payload, JSON_THROW_ON_ERROR),
            ],
            'finish_reason' => 'stop',
        ]],
        'usage' => [
            'prompt_tokens' => 800,
            'completion_tokens' => 350,
            'cost' => $cost,
        ],
    ];
}

function makeWebpBytes(): string
{
    $img = imagecreatetruecolor(32, 20);
    $bg = imagecolorallocate($img, 240, 232, 220);
    imagefill($img, 0, 0, $bg);
    ob_start();
    imagewebp($img);
    $bytes = (string) ob_get_clean();
    imagedestroy($img);

    return $bytes;
}

function seedConcludedSessionWithSwipes(): array
{
    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create([
        'name' => 'Kanso Monograph',
        'brief' => 'Editorial agency showcase with high-contrast serif type and warm paper surfaces.',
    ]);

    $space = app(FeatureSpaceBuilder::class)->build(1);
    $base = Posterior::initial($space);
    $means = $base->means;
    $variances = $base->variances;

    $setWeight = static function (string $feature, float $mean, float $var) use ($base, &$means, &$variances): void {
        $idx = $base->indexOf($feature);
        if ($idx !== null) {
            $means[$idx] = $mean;
            $variances[$idx] = $var;
        }
    };

    $setWeight('type_primary:serif', 1.65, 0.06);
    $setWeight('visual_style:editorial', 1.50, 0.07);
    $setWeight('visual_style:brutalist', -1.45, 0.08);
    $setWeight('ornament_stat_boxes', -1.35, 0.09);
    $setWeight('density', -0.25, 0.70); // unclear
    $setWeight('corners', 0.02, 0.25); // neutral

    $posterior = new Posterior($means, $variances, $base->featureNames, $base->featureSpaceHash);

    $session = EvaluationSession::factory()->concluded()->create([
        'project_id' => $project->id,
        'taxonomy_version' => 1,
        'feature_space_hash' => $space->hash(),
        'posterior' => $posterior->toArray(),
        'flags' => ['mixed_taste' => true],
        'seed' => 4242,
    ]);
    $project->update(['active_session_id' => $session->id]);

    Storage::fake('taste');
    $webpBytes = makeWebpBytes();

    $likedDesigns = [];
    for ($i = 0; $i < 10; $i++) {
        $thumbPath = "captures/like-{$i}-thumb.webp";
        Storage::disk('taste')->put($thumbPath, $webpBytes);

        $design = Design::factory()->create([
            'status' => DesignStatus::Published,
            'site_name' => "Liked Site {$i}",
            'description' => "Editorial serif composition {$i}.",
            'headline_summary' => "Warm editorial #{$i}",
        ]);
        $capture = DesignCapture::factory()->create([
            'design_id' => $design->id,
            'thumb_path' => $thumbPath,
            'fold_path' => $thumbPath,
        ]);
        $design->update(['current_capture_id' => $capture->id]);

        DesignAttribute::factory()->create([
            'design_id' => $design->id,
            'capture_id' => $capture->id,
            'attribute_key' => 'type_primary',
            'value' => 'serif',
            'distribution' => ['serif' => 0.92, 'sans' => 0.08],
            'taxonomy_version' => 1,
            'source' => AttributeSource::Ai,
        ]);
        DesignAttribute::factory()->create([
            'design_id' => $design->id,
            'capture_id' => $capture->id,
            'attribute_key' => 'visual_style',
            'value' => 'editorial',
            'distribution' => ['editorial' => 0.90, 'minimal' => 0.10],
            'taxonomy_version' => 1,
            'source' => AttributeSource::Ai,
        ]);

        // Create two distinct embedding clusters for mixed_taste testing.
        $vec = $i < 5 ? [1.0, 0.1, 0.0, 0.0] : [0.0, 0.1, 1.0, 0.0];
        DesignEmbedding::query()->create([
            'design_id' => $design->id,
            'capture_id' => $capture->id,
            'kind' => 'image',
            'model' => (string) config('taste.embeddings.model', 'google/gemini-embedding-2'),
            'dims' => 4,
            'vector' => EmbeddingVector::fromArray($vec)->toBinary(),
        ]);

        $verdict = $i >= 8 ? SwipeVerdict::SuperLike : SwipeVerdict::Like;
        Swipe::factory()->create([
            'session_id' => $session->id,
            'design_id' => $design->id,
            'round' => 0,
            'position' => $i,
            'verdict' => $verdict,
            'chips' => $i % 2 === 0 ? ['Typography', 'Layout'] : ['Mood'],
            'comment' => $i === 9 ? 'Love the editorial serif hierarchy.' : null,
            'predicted_p' => 0.4 + ($i * 0.05),
        ]);

        $likedDesigns[] = $design;
    }

    $dislikedDesigns = [];
    for ($j = 0; $j < 7; $j++) {
        $thumbPath = "captures/dislike-{$j}-thumb.webp";
        Storage::disk('taste')->put($thumbPath, $webpBytes);

        $design = Design::factory()->create([
            'status' => DesignStatus::Published,
            'site_name' => "Disliked Site {$j}",
            'description' => "Brutalist stat-box grid {$j}.",
            'headline_summary' => "Busy brutalist #{$j}",
        ]);
        $capture = DesignCapture::factory()->create([
            'design_id' => $design->id,
            'thumb_path' => $thumbPath,
            'fold_path' => $thumbPath,
        ]);
        $design->update(['current_capture_id' => $capture->id]);

        DesignAttribute::factory()->create([
            'design_id' => $design->id,
            'capture_id' => $capture->id,
            'attribute_key' => 'visual_style',
            'value' => 'brutalist',
            'distribution' => ['brutalist' => 0.91, 'minimal' => 0.09],
            'taxonomy_version' => 1,
            'source' => AttributeSource::Ai,
        ]);
        DesignAttribute::factory()->create([
            'design_id' => $design->id,
            'capture_id' => $capture->id,
            'attribute_key' => 'ornament_stat_boxes',
            'value' => 'yes',
            'distribution' => ['yes' => 0.92, 'no' => 0.08],
            'taxonomy_version' => 1,
            'source' => AttributeSource::Ai,
        ]);

        Swipe::factory()->create([
            'session_id' => $session->id,
            'design_id' => $design->id,
            'round' => 1,
            'position' => $j,
            'verdict' => SwipeVerdict::Dislike,
            'chips' => ['Too busy'],
            'comment' => $j === 0 ? 'Too many stat boxes.' : null,
            'predicted_p' => 0.25 - ($j * 0.02),
        ]);

        $dislikedDesigns[] = $design;
    }

    return compact('user', 'project', 'session', 'likedDesigns', 'dislikedDesigns');
}

function validWriterPayload(string $likedId, string $dislikedId): array
{
    return [
        'summary' => 'Warm editorial serif direction avoiding brutalist clutter and stat boxes.',
        'directions' => [
            ['name' => 'Warm Editorial Serif', 'share' => 0.55],
            ['name' => 'Minimal Monograph', 'share' => 0.45],
        ],
        'likes' => [
            [
                'attribute' => 'type_primary',
                'value' => 'serif',
                'strength' => 0.82,
                'confidence' => 0.12, // must be overwritten with exporter confidence!
                'why' => 'Consistently favored editorial serif headlines.',
                'evidence' => [$likedId],
            ],
            [
                'attribute' => 'visual_style',
                'value' => 'editorial',
                'strength' => 0.75,
                'confidence' => 0.22,
                'why' => 'Magazine-style asymmetry scored highest.',
                'evidence' => [$likedId],
            ],
        ],
        'dislikes' => [
            [
                'attribute' => 'visual_style',
                'value' => 'brutalist',
                'strength' => 0.72,
                'confidence' => 0.33,
                'why' => 'Harsh brutalist layouts were rejected.',
                'evidence' => [$dislikedId],
            ],
            [
                'attribute' => 'ornament_stat_boxes',
                'value' => 'yes',
                'strength' => 0.68,
                'confidence' => 0.44,
                'why' => 'KPI stat boxes felt generic.',
                'evidence' => [$dislikedId],
            ],
        ],
        'neutral' => [
            ['attribute' => 'corners', 'note' => 'Both sharp and subtle radii worked.'],
        ],
        'unclear' => [
            ['attribute' => 'density', 'note' => 'Mixed reactions on visual density.'],
        ],
        'tensions' => ['Wants strong editorial voice without heavy visual clutter.'],
        'tokens_direction' => [
            'type' => 'High-contrast serif display with quiet sans body.',
            'palette' => 'Warm paper #F6F2EA with deep charcoal ink.',
            'spacing' => 'Wide gutters and generous vertical rhythm.',
            'radius' => 'Crisp 2-4px edges.',
            'imagery' => 'Candid editorial photography.',
        ],
        'do' => ['Lead with editorial serif headlines.'],
        'dont' => ['Avoid brutalist grid scaffolding and KPI stat boxes.'],
        'narrative_md' => "Paragraph 1.\n\nParagraph 2.\n\nParagraph 3.",
    ];
}

beforeEach(function (): void {
    $this->seed(TaxonomyV1Seeder::class);
    config([
        'taste.providers.openrouter.key' => 'or-test-key',
        'taste.providers.openrouter.url' => 'https://openrouter.test/api/v1',
    ]);
});

it('queues GenerateProfileJob when SessionConcluded is dispatched', function (): void {
    Queue::fake();

    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();
    $session = app(EvaluationSessionService::class)->start($project, $user, SessionStartMode::Blank, null, $user, 100);

    app(EvaluationSessionService::class)->conclude($session, $user);

    Queue::assertPushed(GenerateProfileJob::class, function (GenerateProfileJob $job) use ($session, $project): bool {
        return $job->sessionId === $session->id && $job->projectId === $project->id;
    });
});

it('assembles writer input with 8 liked (super likes first), 5 disliked, PNG/JPEG fold thumbnails (never WebP), chips, comments, and mixed_taste clusters', function (): void {
    $ctx = seedConcludedSessionWithSwipes();
    $superLikedIds = [$ctx['likedDesigns'][8]->id, $ctx['likedDesigns'][9]->id];
    $validLikeId = $ctx['likedDesigns'][9]->id;
    $validDislikeId = $ctx['dislikedDesigns'][0]->id;

    $capturedRequest = null;

    Http::fake(function (Request $request) use (&$capturedRequest, $validLikeId, $validDislikeId) {
        $capturedRequest = $request->data();

        return Http::response(encodeProfileModelResponse(validWriterPayload($validLikeId, $validDislikeId)), 200);
    });

    app(GenerateProfileJob::class, ['sessionId' => $ctx['session']->id, 'projectId' => $ctx['project']->id])
        ->handle(app(ProfileWriterService::class));

    expect($capturedRequest)->not->toBeNull();

    // Extract user message parts from OpenRouter payload.
    $messages = $capturedRequest['messages'] ?? [];
    $userMessage = collect($messages)->firstWhere('role', 'user');
    expect($userMessage)->not->toBeNull();

    $contentParts = is_array($userMessage['content']) ? $userMessage['content'] : [['type' => 'text', 'text' => (string) $userMessage['content']]];
    $textPart = collect($contentParts)->firstWhere('type', 'text')['text'] ?? '';
    $imageParts = array_values(array_filter($contentParts, static fn (array $p): bool => ($p['type'] ?? null) === 'image_url'));

    // 8 liked + 5 disliked = 13 fold thumbnails, all converted from WebP to JPEG/PNG (never image/webp).
    expect($imageParts)->toHaveCount(13);
    foreach ($imageParts as $imgPart) {
        $url = $imgPart['image_url']['url'] ?? '';
        expect($url)->not->toContain('image/webp')
            ->and(str_starts_with($url, 'data:image/jpeg;base64,') || str_starts_with($url, 'data:image/png;base64,'))->toBeTrue();
    }

    // Parse JSON payload embedded in the prompt text.
    $jsonStart = strpos($textPart, '{');
    expect($jsonStart)->not->toBeFalse();
    $promptPayload = json_decode(substr($textPart, (int) $jsonStart), true, 512, JSON_THROW_ON_ERROR);

    expect($promptPayload['project']['brief'])->toContain('Editorial agency showcase')
        ->and($promptPayload['top_liked_designs'])->toHaveCount(8)
        ->and($promptPayload['top_disliked_designs'])->toHaveCount(5)
        // Super likes must appear first in top_liked_designs.
        ->and(in_array($promptPayload['top_liked_designs'][0]['design_id'], $superLikedIds, true))->toBeTrue()
        ->and(in_array($promptPayload['top_liked_designs'][1]['design_id'], $superLikedIds, true))->toBeTrue()
        ->and($promptPayload['chips_counts']['overall']['Typography'])->toBe(5)
        ->and($promptPayload['chips_counts']['overall']['Too busy'])->toBe(7)
        ->and($promptPayload['comments'])->toHaveCount(2)
        ->and($promptPayload['mixed_taste'])->toBeTrue()
        ->and($promptPayload['mixed_taste_clusters'])->toHaveCount(2);

    $profile = Profile::query()->where('project_id', $ctx['project']->id)->firstOrFail();
    expect($profile->version)->toBe(1)
        ->and($profile->status)->toBe(ProfileStatus::Draft)
        ->and($profile->writer_output['likes'][0]['confidence'])->toBeGreaterThan(0.9)
        ->and($profile->effective_weights)->toHaveKey('type_primary:serif')
        ->and($profile->narrative_md)->toContain('Paragraph 1.');
});

it('retries once with validation errors on schema failure and fails over on repeated grounding failure', function (): void {
    $ctx = seedConcludedSessionWithSwipes();
    $validLikeId = $ctx['likedDesigns'][9]->id;
    $validDislikeId = $ctx['dislikedDesigns'][0]->id;

    $modelsSeen = [];
    $promptsSeen = [];

    Http::fake(function (Request $request) use (&$modelsSeen, &$promptsSeen, $validLikeId, $validDislikeId) {
        $body = $request->data();
        $model = $body['model'] ?? '';
        $modelsSeen[] = $model;

        $messages = $body['messages'] ?? [];
        $lastUser = collect($messages)->reverse()->firstWhere('role', 'user');
        $promptsSeen[] = is_array($lastUser['content'] ?? null)
            ? json_encode($lastUser['content'])
            : (string) ($lastUser['content'] ?? '');

        $attemptIdx = count($modelsSeen);

        // Attempt 1 (primary claude-sonnet-5.5): invalid schema (missing required fields).
        if ($attemptIdx === 1) {
            return Http::response(encodeProfileModelResponse(['summary' => 'Incomplete'], $model), 200);
        }

        // Attempt 2 (repair retry on primary claude-sonnet-5.5): valid schema, BUT >20% grounding failure (3/4 bad items)!
        if ($attemptIdx === 2) {
            $badGrounding = validWriterPayload($validLikeId, $validDislikeId);
            $badGrounding['likes'][0]['evidence'] = [$validDislikeId]; // wrong verdict
            $badGrounding['likes'][1]['attribute'] = 'bogus_attr'; // unknown attribute
            $badGrounding['dislikes'][0]['attribute'] = 'type_primary'; // wrong direction
            $badGrounding['dislikes'][0]['value'] = 'serif';

            return Http::response(encodeProfileModelResponse($badGrounding, $model), 200);
        }

        // Attempt 3 (failover to openai/gpt-6.2-sol): valid schema and grounded response!
        return Http::response(encodeProfileModelResponse(validWriterPayload($validLikeId, $validDislikeId), $model), 200);
    });

    $profile = app(ProfileWriterService::class)->generateForSession($ctx['session']);

    // Primary had 1 initial attempt + 1 repair retry -> failed over to gpt-6.2-sol.
    expect($modelsSeen)->toBe([
        'anthropic/claude-sonnet-5.5',
        'anthropic/claude-sonnet-5.5',
        'openai/gpt-6.2-sol',
    ])
        ->and($promptsSeen[1])->toContain('failed schema validation')
        ->and($profile->writer_output['summary'])->toContain('Warm editorial serif');

    $calls = AiCall::query()->orderBy('attempt')->get();
    expect($calls)->toHaveCount(3)
        ->and($calls[0]->success)->toBeFalse()
        ->and($calls[1]->success)->toBeFalse()
        ->and($calls[2]->success)->toBeTrue()
        ->and($calls[2]->model)->toBe('openai/gpt-6.2-sol');
});
