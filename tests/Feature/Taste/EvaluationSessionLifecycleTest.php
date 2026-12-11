<?php

declare(strict_types=1);

use App\Enums\Taste\ProfileStatus;
use App\Enums\Taste\ProjectStatus;
use App\Enums\Taste\SessionStartMode;
use App\Enums\Taste\SessionStatus;
use App\Events\Taste\SessionConcluded;
use App\Exceptions\Taste\ActiveSessionAlreadyExistsException;
use App\Exceptions\Taste\InvalidLifecycleTransitionException;
use App\Models\Taste\EvaluationSession;
use App\Models\Taste\Profile;
use App\Models\Taste\Project;
use App\Models\Taste\TaxonomyAttribute;
use App\Models\User;
use App\Services\Taste\Contracts\SessionInitializer;
use App\Services\Taste\EvaluationSessionService;
use Illuminate\Support\Facades\Event;
use Inertia\Testing\AssertableInertia as Assert;
use Sunrice\Admin\Activity\Activity;

function sessionDesigner(): User
{
    $user = User::factory()->create();
    $user->assignRole('designer');

    return $user;
}

it('starts a blank session via the SessionInitializer seam leaving posterior null', function () {
    TaxonomyAttribute::factory()->create(['version' => 3, 'key' => 'visual_style']);

    $user = sessionDesigner();
    $project = Project::factory()->for($user, 'owner')->create(['status' => ProjectStatus::Draft]);

    $initializedWith = [];
    app()->instance(SessionInitializer::class, new class($initializedWith) implements SessionInitializer
    {
        /** @param array<int, array{session_id: string, previous_id: string|null}> $log */
        public function __construct(private array &$log) {}

        public function initialize(EvaluationSession $session, ?EvaluationSession $previousSession = null): void
        {
            $this->log[] = [
                'session_id' => $session->id,
                'previous_id' => $previousSession?->id,
            ];
        }
    });

    $service = app(EvaluationSessionService::class);
    $session = $service->start($project, $user, SessionStartMode::Blank, null, $user, 424242);

    $project->refresh();

    expect($session->status)->toBe(SessionStatus::Running)
        ->and($session->start_mode)->toBe(SessionStartMode::Blank)
        ->and($session->start_from_profile_id)->toBeNull()
        ->and($session->seed)->toBe(424242)
        ->and($session->taxonomy_version)->toBe(3)
        ->and($session->posterior)->toBeNull()
        ->and($session->round_queue)->toBeNull()
        ->and($session->swiper_type)->toBe(User::class)
        ->and((string) $session->swiper_id)->toBe((string) $user->id)
        ->and($project->status)->toBe(ProjectStatus::Evaluating)
        ->and($project->active_session_id)->toBe($session->id)
        ->and($initializedWith)->toBe([
            ['session_id' => $session->id, 'previous_id' => null],
        ]);
});

it('starts from an earlier project confirmed profile and rejects unconfirmed ones', function () {
    $designer = sessionDesigner();

    $earlierProject = Project::factory()->for($designer, 'owner')->profiled()->create(['name' => 'Earlier Editorial']);
    $earlierSession = EvaluationSession::factory()->concluded()->create(['project_id' => $earlierProject->id]);
    $confirmedProfile = Profile::factory()->confirmed($designer)->create([
        'project_id' => $earlierProject->id,
        'session_id' => $earlierSession->id,
    ]);
    $earlierProject->update([
        'active_session_id' => $earlierSession->id,
        'confirmed_profile_id' => $confirmedProfile->id,
    ]);

    $draftProject = Project::factory()->for($designer, 'owner')->create(['name' => 'Other Draft']);
    $draftProfile = Profile::factory()->create(['project_id' => $draftProject->id]);

    $targetProject = Project::factory()->for($designer, 'owner')->create(['name' => 'New Client']);

    // Evaluation page lists only projects with a confirmed profile in the picker.
    $this->actingAs($designer)
        ->get("/admin/taste/projects/{$targetProject->id}/evaluation")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Taste/Projects/Evaluation', false)
            ->has('earlierProjects', 1)
            ->where('earlierProjects.0.id', $earlierProject->id)
            ->where('earlierProjects.0.confirmed_profile_id', $confirmedProfile->id));

    // Reject starting from a draft profile.
    $this->actingAs($designer)
        ->post("/admin/taste/projects/{$targetProject->id}/sessions/start", [
            'start_mode' => 'from_project',
            'start_from_profile_id' => $draftProfile->id,
        ])
        ->assertSessionHasErrors('start_from_profile_id');

    // Start from confirmed profile succeeds.
    $this->actingAs($designer)
        ->post("/admin/taste/projects/{$targetProject->id}/sessions/start", [
            'start_mode' => 'from_project',
            'start_from_profile_id' => $confirmedProfile->id,
        ])
        ->assertRedirect("/admin/taste/projects/{$targetProject->id}/evaluation");

    $targetProject->refresh();
    $started = $targetProject->activeSession;

    expect($targetProject->status)->toBe(ProjectStatus::Evaluating)
        ->and($started)->not->toBeNull()
        ->and($started->start_mode)->toBe(SessionStartMode::FromProject)
        ->and($started->start_from_profile_id)->toBe($confirmedProfile->id)
        ->and($started->posterior)->toBeNull();
});

it('supports reset then restore then reset while keeping one active session and logging everything', function () {
    $designer = sessionDesigner();
    $project = Project::factory()->for($designer, 'owner')->create();

    // 1. Start session S1.
    $this->actingAs($designer)
        ->post("/admin/taste/projects/{$project->id}/sessions/start", ['start_mode' => 'blank'])
        ->assertRedirect("/admin/taste/projects/{$project->id}/evaluation");

    $s1 = $project->fresh()?->activeSession;
    expect($s1)->not->toBeNull();

    // Attach a confirmed profile to S1 to verify reset supersedes it and clears confirmed_profile_id.
    $profile1 = Profile::factory()->confirmed($designer)->create([
        'project_id' => $project->id,
        'session_id' => $s1->id,
    ]);
    $project->update([
        'status' => ProjectStatus::Profiled,
        'confirmed_profile_id' => $profile1->id,
    ]);

    // 2. First reset -> S1 archived with reason & actor, profile1 superseded, S2 running.
    $this->actingAs($designer)
        ->post("/admin/taste/projects/{$project->id}/sessions/reset", [
            'reason' => 'Wrong creative direction',
            'start_mode' => 'blank',
        ])
        ->assertRedirect("/admin/taste/projects/{$project->id}/evaluation");

    $project->refresh();
    $s1->refresh();
    $profile1->refresh();
    $s2 = $project->activeSession;

    expect($project->status)->toBe(ProjectStatus::Evaluating)
        ->and($project->confirmed_profile_id)->toBeNull()
        ->and($s1->status)->toBe(SessionStatus::Archived)
        ->and($s1->archived_reason)->toBe('Wrong creative direction')
        ->and($s1->archived_by)->toBe($designer->id)
        ->and($s1->archived_at)->not->toBeNull()
        ->and($profile1->status)->toBe(ProfileStatus::Superseded)
        ->and($s2)->not->toBeNull()
        ->and($s2->id)->not->toBe($s1->id)
        ->and($s2->status)->toBe(SessionStatus::Running);

    // 3. Restore S1 -> S2 archived, S1 becomes active again.
    $this->actingAs($designer)
        ->post("/admin/taste/projects/{$project->id}/sessions/{$s1->id}/restore")
        ->assertRedirect("/admin/taste/projects/{$project->id}/evaluation");

    $project->refresh();
    $s1->refresh();
    $s2->refresh();

    expect($project->active_session_id)->toBe($s1->id)
        ->and($s1->status)->toBe(SessionStatus::Running)
        ->and($s1->archived_at)->toBeNull()
        ->and($s1->archived_by)->toBeNull()
        ->and($s1->archived_reason)->toBeNull()
        ->and($s2->status)->toBe(SessionStatus::Archived)
        ->and($s2->archived_by)->toBe($designer->id);

    // 4. Reset again -> S1 archived again, S3 running.
    $this->actingAs($designer)
        ->post("/admin/taste/projects/{$project->id}/sessions/reset", [
            'reason' => 'Start fresh after restore',
            'start_mode' => 'continue',
        ])
        ->assertRedirect("/admin/taste/projects/{$project->id}/evaluation");

    $project->refresh();
    $s1->refresh();
    $s3 = $project->activeSession;

    expect($s1->status)->toBe(SessionStatus::Archived)
        ->and($s1->archived_reason)->toBe('Start fresh after restore')
        ->and($s3)->not->toBeNull()
        ->and($s3->id)->not->toBe($s1->id)
        ->and($s3->id)->not->toBe($s2->id)
        ->and($s3->start_mode)->toBe(SessionStartMode::Continue)
        ->and(EvaluationSession::query()->where('project_id', $project->id)->active()->count())->toBe(1)
        ->and(EvaluationSession::query()->where('project_id', $project->id)->archived()->count())->toBe(2);

    // Verify activity log captured the full lifecycle.
    $actions = Activity::query()
        ->where('subject_type', 'taste_project')
        ->where('subject_id', $project->id)
        ->orderBy('id')
        ->pluck('action')
        ->all();

    expect($actions)->toContain(
        'started evaluation',
        'reset evaluation',
        'restored evaluation',
    );
});

it('dispatches conclude hook, supports reopen, and restores concluded sessions as concluded', function () {
    Event::fake([SessionConcluded::class]);

    $designer = sessionDesigner();
    $project = Project::factory()->for($designer, 'owner')->create();
    $service = app(EvaluationSessionService::class);

    $s1 = $service->start($project, $designer, SessionStartMode::Blank, null, $designer);
    $concluded = $service->conclude($s1, $designer);

    expect($concluded->status)->toBe(SessionStatus::Concluded)
        ->and($concluded->concluded_at)->not->toBeNull();

    Event::assertDispatched(SessionConcluded::class, fn (SessionConcluded $event): bool => $event->session->is($s1));

    // Resetting a concluded session and restoring it brings it back as Concluded.
    $s2 = $service->reset($project->fresh(), $designer, $designer, 'Check alternative');
    expect($s1->fresh()->status)->toBe(SessionStatus::Archived)
        ->and($s2->status)->toBe(SessionStatus::Running);

    $restored = $service->restore($s1->fresh(), $designer);
    expect($restored->status)->toBe(SessionStatus::Concluded)
        ->and($s2->fresh()->status)->toBe(SessionStatus::Archived);

    // Reopen ("Keep going") transitions concluded back to running.
    $reopened = $service->reopen($restored, $designer);
    expect($reopened->status)->toBe(SessionStatus::Running)
        ->and($reopened->concluded_at)->toBeNull();
});

it('rejects concurrent or duplicate active session starts with one active session', function () {
    $designer = sessionDesigner();
    $project = Project::factory()->for($designer, 'owner')->create();

    $first = $this->actingAs($designer)
        ->postJson("/admin/taste/projects/{$project->id}/sessions/start", [
            'start_mode' => 'blank',
        ]);

    $second = $this->actingAs($designer)
        ->postJson("/admin/taste/projects/{$project->id}/sessions/start", [
            'start_mode' => 'blank',
        ]);

    $first->assertCreated();
    $second->assertConflict();

    expect(EvaluationSession::query()->where('project_id', $project->id)->active()->count())->toBe(1);

    // Also verify service directly throws ActiveSessionAlreadyExistsException even with stale project instances.
    $staleProject = new Project;
    $staleProject->setRawAttributes($project->getAttributes(), true);
    $staleProject->exists = true;
    $staleProject->status = ProjectStatus::Draft;
    $staleProject->active_session_id = null;

    $service = app(EvaluationSessionService::class);
    expect(fn () => $service->start($staleProject, $designer))
        ->toThrow(ActiveSessionAlreadyExistsException::class);

    expect(EvaluationSession::query()->where('project_id', $project->id)->active()->count())->toBe(1);
});

it('enforces project status transitions and blocks reset or start when done', function () {
    $designer = sessionDesigner();
    $project = Project::factory()->for($designer, 'owner')->create(['status' => ProjectStatus::Draft]);
    $service = app(EvaluationSessionService::class);

    // Cannot skip straight from draft to profiled, designing, or done.
    expect(fn () => $service->transitionStatus($project, ProjectStatus::Done))
        ->toThrow(InvalidLifecycleTransitionException::class);
    expect(fn () => $service->markDesigning($project))
        ->toThrow(InvalidLifecycleTransitionException::class);

    // draft -> evaluating
    $session = $service->start($project, $designer, SessionStartMode::Blank, null, $designer);
    expect($project->fresh()->status)->toBe(ProjectStatus::Evaluating);

    // evaluating -> profiled
    $profile = Profile::factory()->confirmed($designer)->create([
        'project_id' => $project->id,
        'session_id' => $session->id,
    ]);
    $service->markProfiled($project->fresh(), $profile);
    expect($project->fresh()->status)->toBe(ProjectStatus::Profiled)
        ->and($project->fresh()->confirmed_profile_id)->toBe($profile->id);

    // profiled -> designing
    $service->markDesigning($project->fresh());
    expect($project->fresh()->status)->toBe(ProjectStatus::Designing);

    // Reset is allowed from designing -> returns to evaluating.
    $session2 = $service->reset($project->fresh(), $designer, $designer, 'Re-evaluate from designing');
    expect($project->fresh()->status)->toBe(ProjectStatus::Evaluating)
        ->and($project->fresh()->confirmed_profile_id)->toBeNull();

    // Progress back to designing and mark done via HTTP endpoint.
    $profile2 = Profile::factory()->confirmed($designer)->create([
        'project_id' => $project->id,
        'session_id' => $session2->id,
        'version' => 2,
    ]);
    $service->markProfiled($project->fresh(), $profile2);
    $service->markDesigning($project->fresh());

    $this->actingAs($designer)
        ->post("/admin/taste/projects/{$project->id}/status", ['status' => 'done'])
        ->assertRedirect();

    expect($project->fresh()->status)->toBe(ProjectStatus::Done);

    // Done is terminal: reset, restore, and start are blocked.
    expect(fn () => $service->reset($project->fresh(), $designer, $designer, 'Should fail'))
        ->toThrow(InvalidLifecycleTransitionException::class);
    expect(fn () => $service->restore($session->fresh(), $designer))
        ->toThrow(InvalidLifecycleTransitionException::class);
    expect(fn () => $service->transitionStatus($project->fresh(), ProjectStatus::Evaluating))
        ->toThrow(InvalidLifecycleTransitionException::class);
});
