<?php

declare(strict_types=1);

use App\Enums\Taste\DesignStatus;
use App\Enums\Taste\ProfileStatus;
use App\Enums\Taste\SessionStartMode;
use App\Enums\Taste\SessionStatus;
use App\Enums\Taste\SwipeKind;
use App\Enums\Taste\SwipeVerdict;
use App\Events\Taste\SessionConcluded;
use App\Jobs\Taste\ParseSwipeCommentJob;
use App\Models\Taste\Design;
use App\Models\Taste\DesignAttribute;
use App\Models\Taste\EvaluationSession;
use App\Models\Taste\Profile;
use App\Models\Taste\Project;
use App\Models\Taste\Source;
use App\Models\Taste\Swipe;
use App\Models\User;
use App\Services\Taste\Contracts\SwipeSessionDriver;
use App\Services\Taste\EvaluateService;
use App\Services\Taste\Evaluation\DesignItemLoader;
use App\Services\Taste\Evaluation\EngineSettingsFactory;
use App\Services\Taste\Evaluation\FeatureSpaceBuilder;
use App\Services\Taste\EvaluationSessionService;
use App\Services\Taste\Profile\ProfileReviewService;
use Database\Seeders\TaxonomyV1Seeder;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use TasteLab\Decisions\Facades\Decisions;
use TasteLab\PreferenceEngine\Model\Posterior;

beforeEach(function (): void {
    $this->seed(TaxonomyV1Seeder::class);
    Decisions::clearFake();
});

afterEach(function (): void {
    Decisions::clearFake();
});

function integrityCommentDecisions(): void
{
    Decisions::fake([
        '*' => Decisions::response([
            'group_style' => Decisions::choiceAnswer('praises', ['praises' => 0.90, 'criticizes' => 0.05, 'not_mentioned' => 0.05]),
            'group_layout' => Decisions::choiceAnswer('not_mentioned', ['praises' => 0.05, 'criticizes' => 0.05, 'not_mentioned' => 0.90]),
            'group_colour' => Decisions::choiceAnswer('not_mentioned', ['praises' => 0.05, 'criticizes' => 0.05, 'not_mentioned' => 0.90]),
            'group_type' => Decisions::choiceAnswer('criticizes', ['praises' => 0.05, 'criticizes' => 0.88, 'not_mentioned' => 0.07]),
            'group_imagery' => Decisions::choiceAnswer('not_mentioned', ['praises' => 0.05, 'criticizes' => 0.05, 'not_mentioned' => 0.90]),
            'group_shape' => Decisions::choiceAnswer('not_mentioned', ['praises' => 0.05, 'criticizes' => 0.05, 'not_mentioned' => 0.90]),
            'group_detail' => Decisions::choiceAnswer('not_mentioned', ['praises' => 0.05, 'criticizes' => 0.05, 'not_mentioned' => 0.90]),
            'group_mood' => Decisions::choiceAnswer('not_mentioned', ['praises' => 0.05, 'criticizes' => 0.05, 'not_mentioned' => 0.90]),
            'is_actionable_feedback' => Decisions::noulAnswer(0.93),
        ]),
    ]);
}

it('persists per-swipe role, capture and feature snapshot and retagging does not change history', function () {
    Event::fake([SessionConcluded::class]);
    config([
        'taste.evaluation.cold_start_size' => 6,
        'taste.evaluation.round_size' => 4,
        'taste.evaluation.min_swipes' => 30,
    ]);

    $user = User::factory()->create();
    $designs = Design::factory()->count(10)->withCaptureAndAttributes()->create(['status' => DesignStatus::Published]);
    $project = Project::factory()->for($user, 'owner')->create();
    $session = app(EvaluationSessionService::class)->start($project, $user, SessionStartMode::Blank, null, $user, 2468);
    $evaluate = app(EvaluateService::class);

    $cardId = $evaluate->next($session)['current']['design_id'];
    $evaluate->recordSwipe($session->fresh(), $cardId, SwipeVerdict::Like);
    $card2 = $evaluate->next($session->fresh())['current']['design_id'];
    $evaluate->recordSwipe($session->fresh(), $card2, SwipeVerdict::Dislike);

    $swipes = Swipe::query()->where('session_id', $session->id)->orderBy('evidence_sequence')->get();
    expect($swipes)->toHaveCount(2)
        ->and($swipes[0]->kind)->toBe(SwipeKind::Swipe)
        ->and($swipes[0]->evidence_sequence)->toBe(1)
        ->and($swipes[1]->evidence_sequence)->toBe(2)
        ->and($swipes[0]->selection_role)->not->toBeNull()
        ->and($swipes[0]->capture_id)->not->toBeNull()
        ->and($swipes[0]->feature_vector)->toBeArray()
        ->and($swipes[0]->feature_vector['values'] ?? null)->not->toBeNull()
        ->and($session->fresh()->initial_posterior)->not->toBeNull();

    $before = $evaluate->replay($session->fresh(), persist: false);

    // Retag every swiped design aggressively: history must not move.
    DesignAttribute::query()
        ->whereIn('design_id', $swipes->pluck('design_id')->all())
        ->where('attribute_key', 'visual_style')
        ->update(['value' => 'brutalist', 'distribution' => json_encode(['brutalist' => 1.0])]);

    $after = $evaluate->replay($session->fresh(), persist: false);

    foreach ($before->means as $i => $mean) {
        expect($after->means[$i])->toEqualWithDelta($mean, 1e-12);
    }
});

it('rejects panel conclude below the non-skip minimum and records manual stop reason at the minimum', function () {
    Event::fake([SessionConcluded::class]);
    config([
        'taste.evaluation.min_swipes' => 3,
        'taste.evaluation.max_swipes' => 80,
        'taste.evaluation.cold_start_size' => 6,
    ]);

    $user = User::factory()->create();
    $user->assignRole('designer');
    Design::factory()->count(8)->withCaptureAndAttributes()->create(['status' => DesignStatus::Published]);
    $project = Project::factory()->for($user, 'owner')->create();
    $session = app(EvaluationSessionService::class)->start($project, $user, SessionStartMode::Blank, null, $user, 1357);

    $this->actingAs($user)
        ->post("/admin/taste/projects/{$project->id}/sessions/{$session->id}/conclude")
        ->assertSessionHas('error');

    expect($session->fresh()->status)->toBe(SessionStatus::Running);

    $evaluate = app(EvaluateService::class);
    $designs = Design::query()->published()->take(3)->get();
    // Two likes + one skip: skips never count toward the minimum.
    $evaluate->recordSwipe($session->fresh(), $designs[0], SwipeVerdict::Like, actor: $user);
    $evaluate->recordSwipe($session->fresh(), $designs[1], SwipeVerdict::Skip, actor: $user);
    $evaluate->recordSwipe($session->fresh(), $designs[2], SwipeVerdict::Like, actor: $user);

    $this->actingAs($user)
        ->post("/admin/taste/projects/{$project->id}/sessions/{$session->id}/conclude")
        ->assertSessionHas('error');
    expect($session->fresh()->status)->toBe(SessionStatus::Running);

    $cardId = $evaluate->next($session->fresh())['current']['design_id'];
    $evaluate->recordSwipe($session->fresh(), $cardId, SwipeVerdict::Like, actor: $user);

    $this->actingAs($user)
        ->post("/admin/taste/projects/{$project->id}/sessions/{$session->id}/conclude")
        ->assertRedirect();

    $concluded = $session->fresh();
    expect($concluded->status)->toBe(SessionStatus::Concluded)
        ->and($concluded->stop_reason?->value)->toBe('manual')
        ->and($concluded->convergence['stop_reason'] ?? null)->toBe('manual');
});

it('rebuilds a stale draft on a late comment without overwriting edited narrative', function () {
    Queue::fake();
    integrityCommentDecisions();
    config([
        'taste.evaluation.min_swipes' => 2,
        'taste.evaluation.max_swipes' => 80,
        'taste.evaluation.cold_start_size' => 6,
    ]);

    $user = User::factory()->create();
    Design::factory()->count(8)->withCaptureAndAttributes()->create(['status' => DesignStatus::Published]);
    $project = Project::factory()->for($user, 'owner')->create();
    $session = app(EvaluationSessionService::class)->start($project, $user, SessionStartMode::Blank, null, $user, 9753);
    $evaluate = app(EvaluateService::class);

    $c0 = $evaluate->next($session)['current']['design_id'];
    $res = $evaluate->recordSwipe($session->fresh(), $c0, SwipeVerdict::Like, comment: 'Love layout, hate type', actor: $user);
    $c1 = $evaluate->next($session->fresh())['current']['design_id'];
    $evaluate->recordSwipe($session->fresh(), $c1, SwipeVerdict::Dislike, actor: $user);
    $evaluate->finish($session->fresh(), $user);

    $concluded = $session->fresh();
    expect($concluded->status)->toBe(SessionStatus::Concluded);

    // Draft written before the comment was parsed, with a hand-edited narrative.
    $profile = Profile::factory()->create([
        'project_id' => $project->id,
        'session_id' => $session->id,
        'version' => 1,
        'status' => ProfileStatus::Draft,
        'narrative_md' => 'Hand-edited reviewer narrative.',
        'narrative_edited' => true,
        'evidence_revision' => $concluded->evidence_revision,
        'draft_stale' => false,
    ]);

    app()->call([new ParseSwipeCommentJob($res['swipe']->id, $project->id), 'handle']);

    $rebuilt = $profile->fresh();
    $afterSession = $session->fresh();
    expect($rebuilt->narrative_md)->toBe('Hand-edited reviewer narrative.')
        ->and($rebuilt->evidence_revision)->toBe($afterSession->evidence_revision)
        ->and($rebuilt->draft_stale)->toBeFalse()
        ->and($afterSession->evidence_revision)->toBe($concluded->evidence_revision + 1);
});

it('undo rebuilds from snapshots including a delayed comment on an earlier swipe', function () {
    Queue::fake();
    integrityCommentDecisions();
    config([
        'taste.evaluation.min_swipes' => 30,
        'taste.evaluation.cold_start_size' => 6,
    ]);

    $user = User::factory()->create();
    Design::factory()->count(8)->withCaptureAndAttributes()->create(['status' => DesignStatus::Published]);
    $project = Project::factory()->for($user, 'owner')->create();
    $session = app(EvaluationSessionService::class)->start($project, $user, SessionStartMode::Blank, null, $user, 8642);
    $evaluate = app(EvaluateService::class);

    $c0 = $evaluate->next($session)['current']['design_id'];
    $resA = $evaluate->recordSwipe($session->fresh(), $c0, SwipeVerdict::Like, comment: 'Great style, weak type');
    $c1 = $evaluate->next($session->fresh())['current']['design_id'];
    $evaluate->recordSwipe($session->fresh(), $c1, SwipeVerdict::Dislike);

    // Delayed comment lands after B was recorded (B's snapshot predates it).
    app()->call([new ParseSwipeCommentJob($resA['swipe']->id, $project->id), 'handle']);

    $evaluate->undoLast($session->fresh());
    $afterUndo = $session->fresh()->posterior;
    $replayed = $evaluate->replay($session->fresh(), persist: false);

    foreach ($afterUndo['means'] as $i => $mean) {
        expect($replayed->means[$i])->toEqualWithDelta($mean, 1e-12);
        expect($afterUndo['variances'][$i])->toEqualWithDelta($replayed->variances[$i], 1e-12);
    }
});

it('shortlists candidate ids before hydration for a 3000-design library', function () {
    $source = Source::factory()->create();
    $now = now();
    $rows = [];
    for ($i = 0; $i < 3000; $i++) {
        $rows[] = [
            'id' => (string) Str::ulid(),
            'url' => "https://bench-{$i}.example.test",
            'site_name' => "Bench {$i}",
            'source_id' => $source->id,
            'source_kind' => 'gallery',
            'status' => 'published',
            'duplicate_of_id' => null,
            'current_capture_id' => null,
            'description' => 'Benchmark design.',
            'headline_summary' => 'Benchmark design.',
            'quality' => json_encode(['is_high_quality' => 0.9]),
            'industry' => 'saas_devtools',
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }
    foreach (array_chunk($rows, 500) as $chunk) {
        Design::query()->insert($chunk);
    }

    $space = app(FeatureSpaceBuilder::class)->build(1);
    $settings = app(EngineSettingsFactory::class)->fromSession(null);

    $items = app(DesignItemLoader::class)->loadPublishedCandidates($space, $settings, 1, []);

    expect(count($items))->toBeLessThanOrEqual($settings->candidatePoolNearest + $settings->candidatePoolRandom)
        ->and(count($items))->toBeGreaterThan(0);
});

it('marks draft claims wrong and branches confirmed profiles copy-on-write', function () {
    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();
    $session = EvaluationSession::factory()->concluded()->create([
        'project_id' => $project->id,
        'taxonomy_version' => 1,
    ]);
    $space = app(FeatureSpaceBuilder::class)->build(1);
    $session->update(['posterior' => Posterior::initial($space)->toArray()]);

    $profile = Profile::factory()->create([
        'project_id' => $project->id,
        'session_id' => $session->id,
        'status' => ProfileStatus::Draft,
        'effective_weights' => ['type_primary:serif' => 0.82],
        'overrides' => [],
    ]);

    $review = app(ProfileReviewService::class);
    $marked = $review->markClaim($profile, 'type_primary:serif', 'wrong', $user);

    expect($marked->id)->toBe($profile->id)
        ->and($marked->claim_reviews['type_primary:serif']['review'] ?? null)->toBe('wrong')
        ->and($marked->overrides['type_primary:serif']['direction'] ?? null)->toBe('dislike');

    // Confirmed profiles are never mutated by a claim review.
    $confirmed = Profile::factory()->create([
        'project_id' => $project->id,
        'session_id' => $session->id,
        'version' => 2,
        'status' => ProfileStatus::Confirmed,
        'effective_weights' => ['type_primary:serif' => 0.82],
        'overrides' => [],
        'confirmed_by' => $user->id,
        'confirmed_at' => now(),
    ]);
    $branched = $review->markClaim($confirmed, 'type_primary:serif', 'doesnt_matter', $user);

    expect($branched->id)->not->toBe($confirmed->id)
        ->and($branched->status)->toBe(ProfileStatus::Draft)
        ->and($confirmed->fresh()->overrides)->toBe([])
        ->and($branched->claim_reviews['type_primary:serif']['review'] ?? null)->toBe('doesnt_matter');
});

it('corrects a comment interpretation preserving the original reading', function () {
    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();
    $session = EvaluationSession::factory()->concluded()->create([
        'project_id' => $project->id,
        'taxonomy_version' => 1,
    ]);
    $space = app(FeatureSpaceBuilder::class)->build(1);
    $session->update(['posterior' => Posterior::initial($space)->toArray()]);

    $design = Design::factory()->withCaptureAndAttributes()->create(['status' => DesignStatus::Published]);
    $swipe = Swipe::factory()->create([
        'session_id' => $session->id,
        'design_id' => $design->id,
        'kind' => SwipeKind::Swipe,
        'evidence_sequence' => 1,
        'verdict' => SwipeVerdict::Like,
        'comment' => 'Love layout, hate type',
        'parsed_signals' => [
            'actionable' => true,
            'groups' => [
                'Layout' => ['choice' => 'praises', 'probabilities' => ['praises' => 0.9], 'applied_direction' => 'like'],
                'Type' => ['choice' => 'praises', 'probabilities' => ['praises' => 0.8], 'applied_direction' => 'like'],
            ],
        ],
        'feature_vector' => EvaluateService::featureSnapshot($space->encode(['visual_style' => 'editorial'])),
        'feature_space_hash' => $space->hash(),
    ]);

    $profile = Profile::factory()->create([
        'project_id' => $project->id,
        'session_id' => $session->id,
        'status' => ProfileStatus::Draft,
    ]);

    $synced = app(ProfileReviewService::class)->correctCommentInterpretation($profile, $swipe->id, 'Type', 'dislike', $user);

    $freshSwipe = $swipe->fresh();
    expect($freshSwipe->parsed_signals['groups']['Type']['applied_direction'])->toBe('dislike')
        ->and($freshSwipe->parsed_signals['groups']['Type']['original_applied_direction'])->toBe('like')
        ->and($synced->evidence_revision)->toBe($session->fresh()->evidence_revision);
});

it('queues a short targeted round for a disputed trait', function () {
    $user = User::factory()->create();
    Design::factory()->count(24)->withCaptureAndAttributes()->create(['status' => DesignStatus::Published]);
    $project = Project::factory()->for($user, 'owner')->create();
    $session = EvaluationSession::factory()->concluded()->create([
        'project_id' => $project->id,
        'taxonomy_version' => 1,
        'seed' => 1122,
    ]);
    $space = app(FeatureSpaceBuilder::class)->build(1);
    $session->update([
        'posterior' => Posterior::initial($space)->toArray(),
        'round_queue' => [],
    ]);
    $project->update(['active_session_id' => $session->id]);

    $profile = Profile::factory()->create([
        'project_id' => $project->id,
        'session_id' => $session->id,
        'status' => ProfileStatus::Draft,
    ]);

    $reopened = app(ProfileReviewService::class)->refineWithMoreSwipes($profile, ['type_primary'], $user, 5);

    expect($reopened->status)->toBe(SessionStatus::Running)
        ->and(count($reopened->round_queue ?? []))->toBeLessThanOrEqual(5)
        ->and(count($reopened->round_queue ?? []))->toBeGreaterThan(0);
});

it('exposes round telemetry and two-findings summary from the swipe driver', function () {
    Event::fake([SessionConcluded::class]);
    config([
        'taste.evaluation.min_swipes' => 30,
        'taste.evaluation.cold_start_size' => 6,
    ]);

    $user = User::factory()->create();
    Design::factory()->count(10)->withCaptureAndAttributes()->create(['status' => DesignStatus::Published]);
    $project = Project::factory()->for($user, 'owner')->create();
    $session = app(EvaluationSessionService::class)->start($project, $user, SessionStartMode::Blank, null, $user, 3344);
    $evaluate = app(EvaluateService::class);

    $c0 = $evaluate->next($session)['current']['design_id'];
    $evaluate->recordSwipe($session->fresh(), $c0, SwipeVerdict::Like);
    $c1 = $evaluate->next($session->fresh())['current']['design_id'];
    $evaluate->recordSwipe($session->fresh(), $c1, SwipeVerdict::Skip);
    $evaluate->undoLast($session->fresh());

    $driver = app(SwipeSessionDriver::class);
    $next = $driver->next($session->fresh());
    $arr = $next->toArray();

    expect($arr['telemetry'] ?? null)->toBeArray()
        ->and($arr['telemetry']['skips'] ?? null)->toBe(0)
        ->and($arr['telemetry']['undos'] ?? null)->toBe(1)
        ->and($arr['telemetry']['non_skip_swipes'] ?? null)->toBe(1)
        ->and($arr['telemetry']['rounds'] ?? null)->toBeArray();

    $summary = $driver->summary($session->fresh())->toArray();
    expect($summary['findings'] ?? null)->toBeArray()
        ->and(count($summary['findings'] ?? []))->toBeLessThanOrEqual(2)
        ->and($summary['open_question'] ?? null)->not->toBeNull()
        ->and($summary['next_round_purpose'] ?? null)->not->toBeNull();
});
