<?php

declare(strict_types=1);

use App\Enums\Taste\SessionStartMode;
use App\Enums\Taste\SessionStatus;
use App\Enums\Taste\SwipeVerdict;
use App\Enums\Taste\SwipeWhyChip;
use App\Events\Taste\SessionConcluded;
use App\Models\Taste\Design;
use App\Models\Taste\DesignCapture;
use App\Models\Taste\Project;
use App\Models\Taste\Swipe;
use App\Models\User;
use App\Services\Taste\Contracts\SwipeSessionDriver;
use App\Services\Taste\EvaluateSwipeSessionDriver;
use App\Services\Taste\EvaluationSessionService;
use Database\Seeders\TaxonomyV1Seeder;
use Illuminate\Support\Facades\Event;
use Inertia\Testing\AssertableInertia as Assert;
use TasteLab\Decisions\Facades\Decisions;

beforeEach(function (): void {
    $this->seed(TaxonomyV1Seeder::class);
    Decisions::fake([
        '*' => Decisions::response([
            'group_style' => Decisions::choiceAnswer('not_mentioned', ['praises' => 0.05, 'criticizes' => 0.05, 'not_mentioned' => 0.90]),
            'group_layout' => Decisions::choiceAnswer('not_mentioned', ['praises' => 0.05, 'criticizes' => 0.05, 'not_mentioned' => 0.90]),
            'group_colour' => Decisions::choiceAnswer('not_mentioned', ['praises' => 0.05, 'criticizes' => 0.05, 'not_mentioned' => 0.90]),
            'group_type' => Decisions::choiceAnswer('praises', ['praises' => 0.85, 'criticizes' => 0.05, 'not_mentioned' => 0.10]),
            'group_imagery' => Decisions::choiceAnswer('not_mentioned', ['praises' => 0.05, 'criticizes' => 0.05, 'not_mentioned' => 0.90]),
            'group_shape' => Decisions::choiceAnswer('not_mentioned', ['praises' => 0.05, 'criticizes' => 0.05, 'not_mentioned' => 0.90]),
            'group_detail' => Decisions::choiceAnswer('not_mentioned', ['praises' => 0.05, 'criticizes' => 0.05, 'not_mentioned' => 0.90]),
            'group_mood' => Decisions::choiceAnswer('not_mentioned', ['praises' => 0.05, 'criticizes' => 0.05, 'not_mentioned' => 0.90]),
            'is_actionable_feedback' => Decisions::noulAnswer(0.90),
        ]),
    ]);
});

afterEach(function (): void {
    Decisions::clearFake();
});

function swipeUser(string $role = 'designer'): User
{
    $user = User::factory()->create();
    $user->assignRole($role);

    return $user;
}

function createPublishedLibrary(int $count = 12, bool $withAttributes = true): void
{
    if ($withAttributes) {
        Design::factory()->count($count)->withCaptureAndAttributes()->create();

        return;
    }

    Design::factory()->count($count)->create()->each(function (Design $design): void {
        $capture = DesignCapture::factory()->for($design)->create();
        $design->forceFill(['current_capture_id' => $capture->id])->saveQuietly();
    });
}

it('binds EvaluateSwipeSessionDriver as the default SwipeSessionDriver', function () {
    expect(app(SwipeSessionDriver::class))->toBeInstanceOf(EvaluateSwipeSessionDriver::class);
});

it('enforces authentication and designer permissions on swipe page and session endpoints', function () {
    $designer = swipeUser('designer');
    $viewer = swipeUser('viewer');
    $project = Project::factory()->for($designer, 'owner')->create();
    $session = app(EvaluationSessionService::class)->start($project, $designer, SessionStartMode::Blank, null, $designer);

    // Unauthenticated users cannot access swipe UI or JSON endpoints.
    $this->get("/admin/taste/projects/{$project->id}/swipe")->assertRedirect('/admin/login');
    $this->getJson("/admin/taste/sessions/{$session->id}/next")->assertUnauthorized();
    $this->postJson("/admin/taste/sessions/{$session->id}/swipes", [])->assertUnauthorized();
    $this->deleteJson("/admin/taste/sessions/{$session->id}/swipes/last")->assertUnauthorized();
    $this->postJson("/admin/taste/sessions/{$session->id}/finish")->assertUnauthorized();
    $this->getJson("/admin/taste/sessions/{$session->id}/summary")->assertUnauthorized();

    // Viewer is forbidden from swipe UI and all 5 endpoints.
    $this->actingAs($viewer)->get("/admin/taste/projects/{$project->id}/swipe")->assertForbidden();
    $this->actingAs($viewer)->getJson("/admin/taste/sessions/{$session->id}/next")->assertForbidden();
    $this->actingAs($viewer)->postJson("/admin/taste/sessions/{$session->id}/swipes", [])->assertForbidden();
    $this->actingAs($viewer)->deleteJson("/admin/taste/sessions/{$session->id}/swipes/last")->assertForbidden();
    $this->actingAs($viewer)->postJson("/admin/taste/sessions/{$session->id}/finish")->assertForbidden();
    $this->actingAs($viewer)->getJson("/admin/taste/sessions/{$session->id}/summary")->assertForbidden();
});

it('renders the swipe page with initial card, 3 prefetch cards, hidden source, and 11 why chips', function () {
    createPublishedLibrary(8);
    // Non-published designs must never appear in swipe rounds.
    Design::factory()->pending()->create();
    Design::factory()->inReview()->create();
    Design::factory()->rejected()->create();

    $designer = swipeUser('designer');
    $project = Project::factory()->for($designer, 'owner')->create();
    $session = app(EvaluationSessionService::class)->start($project, $designer, SessionStartMode::Blank, null, $designer, 12345);

    $this->actingAs($designer)
        ->get("/admin/taste/projects/{$project->id}/swipe")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Taste/Projects/Swipe', false)
            ->where('project.id', $project->id)
            ->where('session.id', $session->id)
            ->where('initialState.hide_source', true)
            ->where('initialState.round.round', 0)
            ->where('initialState.round.round_size', 8)
            ->has('initialState.card')
            ->has('initialState.prefetch', 3)
            ->has('whyChips', 11));

    // Signed taste-storage URLs are issued for capture screenshots.
    $next = $this->actingAs($designer)
        ->getJson("/admin/taste/sessions/{$session->id}/next")
        ->assertOk()
        ->json();

    expect($next['card']['fold_url'])->toContain('/taste-storage/')
        ->and($next['card']['full_url'])->toContain('/taste-storage/')
        ->and($next['card']['mobile_url'])->toContain('/taste-storage/')
        ->and($next['card']['blurhash'])->not->toBeNull();
});

it('renders a clean empty state on swipe page when no session is active', function () {
    $designer = swipeUser('designer');
    $project = Project::factory()->for($designer, 'owner')->create();

    $this->actingAs($designer)
        ->get("/admin/taste/projects/{$project->id}/swipe")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Taste/Projects/Swipe', false)
            ->where('session', null)
            ->where('initialState', null));
});

it('records swipes with telemetry, enforces validation, and handles idempotency keys harmlessly', function () {
    createPublishedLibrary(6);
    $designer = swipeUser('designer');
    $project = Project::factory()->for($designer, 'owner')->create();
    $session = app(EvaluationSessionService::class)->start($project, $designer, SessionStartMode::Blank, null, $designer, 99);

    $next = $this->actingAs($designer)
        ->getJson("/admin/taste/sessions/{$session->id}/next")
        ->assertOk()
        ->json();

    $designId = $next['card']['design_id'];

    // Validation rejects invalid verdict, unknown chips, duplicate chips, negative dwell, and mismatched Idempotency-Key.
    $this->actingAs($designer)
        ->postJson("/admin/taste/sessions/{$session->id}/swipes", [
            'design_id' => $designId,
            'verdict' => 'invalid_verdict',
            'chips' => ['typography', 'typography', 'unknown_chip'],
            'dwell_ms' => -10,
        ], ['Idempotency-Key' => "{$session->id}:wrong-design"])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['verdict', 'chips.0', 'chips.1', 'chips.2', 'dwell_ms', 'idempotency_key']);

    // Valid swipe with all telemetry fields persists cleanly.
    $first = $this->actingAs($designer)
        ->postJson("/admin/taste/sessions/{$session->id}/swipes", [
            'design_id' => $designId,
            'verdict' => SwipeVerdict::SuperLike->value,
            'chips' => [SwipeWhyChip::Typography->value, SwipeWhyChip::Spacing->value],
            'comment' => 'Great editorial proportions',
            'dwell_ms' => 3450,
            'expanded' => true,
            'viewed_mobile' => true,
        ], ['Idempotency-Key' => "{$session->id}:{$designId}"])
        ->assertCreated()
        ->json();

    expect($first['idempotent_replay'])->toBeFalse()
        ->and($first['round']['total_swipes'])->toBe(1)
        ->and($first['can_undo'])->toBeTrue();

    $swipe = Swipe::query()->findOrFail($first['swipe_id']);
    expect($swipe->verdict)->toBe(SwipeVerdict::SuperLike)
        ->and($swipe->chips)->toBe(['typography', 'spacing'])
        ->and($swipe->comment)->toBe('Great editorial proportions')
        ->and($swipe->dwell_ms)->toBe(3450)
        ->and($swipe->expanded)->toBeTrue()
        ->and($swipe->viewed_mobile)->toBeTrue();

    // Double-submit / retry with same session_id:design_id replays idempotently without creating a duplicate row.
    $replay = $this->actingAs($designer)
        ->postJson("/admin/taste/sessions/{$session->id}/swipes", [
            'design_id' => $designId,
            'verdict' => SwipeVerdict::SuperLike->value,
            'chips' => ['typography', 'spacing'],
            'dwell_ms' => 3450,
            'expanded' => true,
            'viewed_mobile' => true,
        ], ['Idempotency-Key' => "{$session->id}:{$designId}"])
        ->assertOk()
        ->json();

    expect($replay['idempotent_replay'])->toBeTrue()
        ->and($replay['swipe_id'])->toBe($first['swipe_id'])
        ->and($replay['round']['total_swipes'])->toBe(1)
        ->and(Swipe::query()->where('session_id', $session->id)->count())->toBe(1);

    // Resuming (/next) picks up exactly at card #2.
    $resumed = $this->actingAs($designer)
        ->getJson("/admin/taste/sessions/{$session->id}/next")
        ->assertOk()
        ->json();

    expect($resumed['card']['design_id'])->toBe($next['prefetch'][0]['design_id'])
        ->and($resumed['round']['position'])->toBe(1);
});

it('undoes only the last swipe, restores posterior and card position, and allows re-swiping', function () {
    createPublishedLibrary(5);
    $designer = swipeUser('designer');
    $project = Project::factory()->for($designer, 'owner')->create();
    $session = app(EvaluationSessionService::class)->start($project, $designer, SessionStartMode::Blank, null, $designer, 777);

    // Undo fails when there are no swipes yet.
    $this->actingAs($designer)
        ->deleteJson("/admin/taste/sessions/{$session->id}/swipes/last")
        ->assertUnprocessable();

    $initial = $this->actingAs($designer)
        ->getJson("/admin/taste/sessions/{$session->id}/next")
        ->assertOk()
        ->json();

    $d1 = $initial['card']['design_id'];
    $d2 = $initial['prefetch'][0]['design_id'];

    $this->actingAs($designer)->postJson("/admin/taste/sessions/{$session->id}/swipes", [
        'design_id' => $d1,
        'verdict' => 'like',
    ])->assertCreated();

    $posteriorBeforeSecond = $session->fresh()?->posterior;

    $this->actingAs($designer)->postJson("/admin/taste/sessions/{$session->id}/swipes", [
        'design_id' => $d2,
        'verdict' => 'dislike',
    ])->assertCreated();

    // First undo succeeds and restores posterior and d2 back to the top of the queue.
    $undone = $this->actingAs($designer)
        ->deleteJson("/admin/taste/sessions/{$session->id}/swipes/last")
        ->assertOk()
        ->json();

    expect($undone['restored_design_id'])->toBe($d2)
        ->and($undone['can_undo'])->toBeFalse()
        ->and($undone['round']['total_swipes'])->toBe(1)
        ->and($session->fresh()?->posterior)->toBe($posteriorBeforeSecond);

    // Second consecutive undo is rejected (undo of last swipe only).
    $this->actingAs($designer)
        ->deleteJson("/admin/taste/sessions/{$session->id}/swipes/last")
        ->assertUnprocessable();

    // Next card is d2 again, and re-swiping it works cleanly.
    $afterUndo = $this->actingAs($designer)
        ->getJson("/admin/taste/sessions/{$session->id}/next")
        ->assertOk()
        ->json();

    expect($afterUndo['card']['design_id'])->toBe($d2)
        ->and($afterUndo['can_undo'])->toBeFalse();

    $reswiped = $this->actingAs($designer)->postJson("/admin/taste/sessions/{$session->id}/swipes", [
        'design_id' => $d2,
        'verdict' => 'like',
    ])->assertCreated()->json();

    expect($reswiped['can_undo'])->toBeTrue()
        ->and($reswiped['round']['total_swipes'])->toBe(2);
});

it('serves round break summary at end of round and advances to next round without repeating designs', function () {
    config()->set('taste.evaluation.cold_start_size', 4);
    config()->set('taste.evaluation.round_size', 3);

    createPublishedLibrary(8, withAttributes: true);
    $designer = swipeUser('designer');
    $project = Project::factory()->for($designer, 'owner')->create();
    $session = app(EvaluationSessionService::class)->start($project, $designer, SessionStartMode::Blank, null, $designer, 555);

    $seen = [];

    for ($i = 0; $i < 4; $i++) {
        $next = $this->actingAs($designer)
            ->getJson("/admin/taste/sessions/{$session->id}/next")
            ->assertOk()
            ->json();

        $designId = $next['card']['design_id'];
        $seen[] = $designId;

        $res = $this->actingAs($designer)->postJson("/admin/taste/sessions/{$session->id}/swipes", [
            'design_id' => $designId,
            'verdict' => $i === 3 ? 'skip' : ($i % 2 === 0 ? 'like' : 'dislike'),
            'chips' => $i % 2 === 0 ? ['typography'] : ['too_busy'],
            'comment' => $i === 0 ? 'Love the serif scale' : null,
        ])->assertCreated()->json();

        expect($res['round_just_completed'])->toBe($i === 3);
    }

    // Calling /next without ?advance=1 preserves the round-break interstitial state.
    $breakState = $this->actingAs($designer)
        ->getJson("/admin/taste/sessions/{$session->id}/next")
        ->assertOk()
        ->json();

    expect($breakState['round']['round'])->toBe(0)
        ->and($breakState['round']['round_complete'])->toBeTrue()
        ->and($breakState['card'])->toBeNull()
        ->and($breakState['round_summary']['headline'])->toBe("Here's what we're seeing so far")
        ->and(count($breakState['round_summary']['chips']))->toBeGreaterThanOrEqual(3);

    // Summary endpoint returns 3–5 chips directly too.
    $summary = $this->actingAs($designer)
        ->getJson("/admin/taste/sessions/{$session->id}/summary")
        ->assertOk()
        ->json();

    expect(count($summary['chips']))->toBeGreaterThanOrEqual(3)
        ->and(count($summary['chips']))->toBeLessThanOrEqual(5)
        ->and($summary['skipped_count'])->toBe(1);

    // Advancing loads Round 1 with unseen designs only.
    $round1 = $this->actingAs($designer)
        ->getJson("/admin/taste/sessions/{$session->id}/next?advance=1")
        ->assertOk()
        ->json();

    expect($round1['round']['round'])->toBe(1)
        ->and($round1['round']['round_size'])->toBe(3)
        ->and($round1['card'])->not->toBeNull()
        ->and($seen)->not->toContain($round1['card']['design_id']);
});

it('blocks finish before min_swipes, allows finish after min_swipes, and supports convergence + keep going', function () {
    Event::fake([SessionConcluded::class]);

    config()->set('taste.evaluation.min_swipes', 3);
    config()->set('taste.evaluation.max_swipes', 8);
    config()->set('taste.evaluation.cold_start_size', 5);
    config()->set('taste.evaluation.round_size', 5);

    createPublishedLibrary(12);
    $designer = swipeUser('designer');
    $project = Project::factory()->for($designer, 'owner')->create();
    $session = app(EvaluationSessionService::class)->start($project, $designer, SessionStartMode::Blank, null, $designer, 2026);

    // Record 2 swipes (< min_swipes 3) -> finish must be rejected.
    for ($i = 0; $i < 2; $i++) {
        $next = $this->actingAs($designer)->getJson("/admin/taste/sessions/{$session->id}/next")->assertOk()->json();
        $res = $this->actingAs($designer)->postJson("/admin/taste/sessions/{$session->id}/swipes", [
            'design_id' => $next['card']['design_id'],
            'verdict' => 'like',
        ])->assertCreated()->json();

        expect($res['can_finish'])->toBeFalse();
    }

    $this->actingAs($designer)
        ->postJson("/admin/taste/sessions/{$session->id}/finish")
        ->assertUnprocessable();

    // 3rd swipe unlocks can_finish and allows finishing early.
    $next3 = $this->actingAs($designer)->getJson("/admin/taste/sessions/{$session->id}/next")->assertOk()->json();
    $res3 = $this->actingAs($designer)->postJson("/admin/taste/sessions/{$session->id}/swipes", [
        'design_id' => $next3['card']['design_id'],
        'verdict' => 'like',
    ])->assertCreated()->json();

    expect($res3['can_finish'])->toBeTrue();

    $finished = $this->actingAs($designer)
        ->postJson("/admin/taste/sessions/{$session->id}/finish")
        ->assertOk()
        ->json();

    expect($finished['session_status'])->toBe(SessionStatus::Concluded->value)
        ->and($finished['total_swipes'])->toBe(3)
        ->and($finished['profile_url'])->toBe("/admin/taste/projects/{$project->id}/profile");

    Event::assertDispatched(SessionConcluded::class);

    // Swiping on a concluded session is rejected until reopened.
    $this->actingAs($designer)
        ->postJson("/admin/taste/sessions/{$session->id}/swipes", [
            'design_id' => $next3['prefetch'][0]['design_id'],
            'verdict' => 'like',
        ])
        ->assertUnprocessable();

    // "Keep going" reopens the session and permits additional swipes.
    $this->actingAs($designer)
        ->postJson("/admin/taste/projects/{$project->id}/sessions/{$session->id}/reopen")
        ->assertOk();

    expect($session->fresh()?->flags['reopened_at_swipes'] ?? null)->toBe(3);

    $resumed = $this->actingAs($designer)
        ->getJson("/admin/taste/sessions/{$session->id}/next")
        ->assertOk()
        ->json();

    expect($resumed['session_status'])->toBe('running')
        ->and($resumed['card'])->not->toBeNull();
});

it('rejects archived sessions across all swipe endpoints', function () {
    createPublishedLibrary(4);
    $designer = swipeUser('designer');
    $project = Project::factory()->for($designer, 'owner')->create();
    $service = app(EvaluationSessionService::class);
    $s1 = $service->start($project, $designer, SessionStartMode::Blank, null, $designer);
    $service->reset($project->fresh(), $designer, $designer, 'Archived for test');

    $this->actingAs($designer)->getJson("/admin/taste/sessions/{$s1->id}/next")->assertUnprocessable();
    $this->actingAs($designer)->getJson("/admin/taste/sessions/{$s1->id}/summary")->assertUnprocessable();
    $this->actingAs($designer)->deleteJson("/admin/taste/sessions/{$s1->id}/swipes/last")->assertUnprocessable();
    $this->actingAs($designer)->postJson("/admin/taste/sessions/{$s1->id}/finish")->assertUnprocessable();
});
