<?php

declare(strict_types=1);

use App\Enums\Taste\ProjectStatus;
use App\Models\Taste\EvaluationSession;
use App\Models\Taste\Profile;
use App\Models\Taste\Project;
use App\Models\Taste\TaxonomyAttribute;
use App\Models\User;
use Database\Seeders\TaxonomyV1Seeder;
use Inertia\Testing\AssertableInertia as Assert;
use Sunrice\Admin\Activity\Activity;

function projectUserWithRole(string $role): User
{
    $user = User::factory()->create();
    $user->assignRole($role);

    return $user;
}

it('lists projects with mine/all scope, status filter, and search', function () {
    $designer = projectUserWithRole('designer');
    $other = projectUserWithRole('designer');

    $matchMine = Project::factory()->for($designer, 'owner')->create([
        'name' => 'Aurora Editorial',
        'client_name' => 'Aurora Press',
        'status' => ProjectStatus::Evaluating,
    ]);
    Project::factory()->for($designer, 'owner')->create([
        'name' => 'Aurora Draft',
        'status' => ProjectStatus::Draft,
    ]);
    $matchOther = Project::factory()->for($other, 'owner')->create([
        'name' => 'Aurora Studio',
        'status' => ProjectStatus::Evaluating,
    ]);
    $activeSession = EvaluationSession::factory()->create(['project_id' => $matchMine->id]);
    $matchMine->update(['active_session_id' => $activeSession->id]);

    // Default scope=all returns all projects.
    $this->actingAs($designer)
        ->get('/admin/taste/projects')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Taste/Projects/Index', false)
            ->has('projects.data', 3));

    // Filter scope=mine + status=evaluating + search=Aurora.
    $this->actingAs($designer)
        ->get('/admin/taste/projects?scope=mine&status=evaluating&search=Aurora')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Taste/Projects/Index', false)
            ->where('filters.scope', 'mine')
            ->where('filters.status', 'evaluating')
            ->where('filters.search', 'Aurora')
            ->has('projects.data', 1)
            ->where('projects.data.0.id', $matchMine->id)
            ->where('projects.data.0.id', fn (string $id): bool => $id !== $matchOther->id));
});

it('creates, edits, archives, and restores projects and logs every change', function () {
    $this->seed(TaxonomyV1Seeder::class);
    $designer = projectUserWithRole('designer');

    // Create project.
    $response = $this->actingAs($designer)
        ->post('/admin/taste/projects', [
            'name' => 'Kanso Studio Redesign',
            'client_name' => 'Kanso Partners',
            'industry' => 'agency_studio',
            'brief' => "## Goal\nQuiet editorial flagship.\n\n- Home\n- Work",
        ]);

    $project = Project::query()->where('name', 'Kanso Studio Redesign')->firstOrFail();

    $response->assertRedirect("/admin/taste/projects/{$project->id}");

    expect($project->status)->toBe(ProjectStatus::Draft)
        ->and($project->owner_id)->toBe($designer->id)
        ->and($project->industry)->toBe('agency_studio');

    // Reject invalid taxonomy industry.
    $this->actingAs($designer)
        ->post('/admin/taste/projects', [
            'name' => 'Invalid Industry Job',
            'industry' => 'not_a_real_industry',
        ])
        ->assertSessionHasErrors('industry');

    // Edit project.
    $this->actingAs($designer)
        ->put("/admin/taste/projects/{$project->id}", [
            'name' => 'Kanso Flagship v2',
            'client_name' => 'Kanso Partners',
            'industry' => 'architecture_real_estate',
            'brief' => "## Updated Goal\nArchitectural monograph.",
        ])
        ->assertRedirect("/admin/taste/projects/{$project->id}");

    $project->refresh();
    expect($project->name)->toBe('Kanso Flagship v2')
        ->and($project->industry)->toBe('architecture_real_estate');

    // Archive (soft delete) project.
    $this->actingAs($designer)
        ->delete("/admin/taste/projects/{$project->id}")
        ->assertRedirect('/admin/taste/projects');

    expect(Project::query()->find($project->id))->toBeNull()
        ->and(Project::withTrashed()->find($project->id))->not->toBeNull();

    // Visible under trashed=1.
    $this->actingAs($designer)
        ->get('/admin/taste/projects?trashed=1')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('filters.trashed', true)
            ->has('projects.data', 1)
            ->where('projects.data.0.id', $project->id));

    // Restore project.
    $this->actingAs($designer)
        ->from('/admin/taste/projects?trashed=1')
        ->post("/admin/taste/projects/{$project->id}/restore")
        ->assertRedirect('/admin/taste/projects?trashed=1');

    expect(Project::query()->find($project->id))->not->toBeNull();

    // Verify activity log recorded created, updated, archived, restored.
    $actions = Activity::query()
        ->where('subject_type', 'taste_project')
        ->where('subject_id', $project->id)
        ->orderBy('id')
        ->pluck('action')
        ->all();

    expect($actions)->toBe(['created', 'updated', 'archived', 'restored']);

    // Show page includes history and taxonomy industry label.
    $this->actingAs($designer)
        ->get("/admin/taste/projects/{$project->id}?tab=history")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Taste/Projects/Show', false)
            ->where('activeTab', 'history')
            ->where('project.industry_label', 'Architecture & real estate')
            ->has('history', 4));

    // Edit page renders with project and taxonomy industries.
    $this->actingAs($designer)
        ->get("/admin/taste/projects/{$project->id}/edit")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Taste/Projects/Edit', false)
            ->where('project.id', $project->id)
            ->has('industries'));
});

it('renders the create page for a user with taste.create.run', function () {
    $designer = projectUserWithRole('designer');
    $project = Project::factory()->for($designer, 'owner')->create();

    expect($designer->can('taste.create.run'))->toBeTrue();

    $this->actingAs($designer)
        ->get("/admin/taste/projects/{$project->id}/create")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Taste/Projects/CreateRuns', false)
            ->where('project.id', $project->id)
            ->where('canRunCreate', true));
});

it('uses latest taxonomy industry options on project creation page', function () {
    TaxonomyAttribute::factory()->choice()->create([
        'key' => 'industry',
        'version' => 2,
        'options' => [
            'custom_vertical' => 'Custom Vertical',
        ],
        'in_preference_model' => false,
    ]);

    $designer = projectUserWithRole('designer');

    $this->actingAs($designer)
        ->get('/admin/taste/projects/create')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Taste/Projects/Create', false)
            ->where('industries', ['custom_vertical' => 'Custom Vertical']));
});

it('enforces designer and viewer permissions across project and session endpoints', function () {
    $designer = projectUserWithRole('designer');
    $viewer = projectUserWithRole('viewer');

    $project = Project::factory()->for($designer, 'owner')->create();
    $sourceProfile = Profile::factory()->confirmed($designer)->create();

    // Viewer can read projects list, show, profile, and create-runs placeholder.
    $this->actingAs($viewer)->get('/admin/taste/projects')->assertOk();
    $this->actingAs($viewer)->get("/admin/taste/projects/{$project->id}")->assertOk();
    $this->actingAs($viewer)->get("/admin/taste/projects/{$project->id}/profile")->assertOk();
    $this->actingAs($viewer)->get("/admin/taste/projects/{$project->id}/create")->assertOk();

    // Viewer cannot create, edit, archive, restore, transition status, or manage evaluations.
    $this->actingAs($viewer)->get('/admin/taste/projects/create')->assertForbidden();
    $this->actingAs($viewer)->post('/admin/taste/projects', ['name' => 'Blocked'])->assertForbidden();
    $this->actingAs($viewer)->get("/admin/taste/projects/{$project->id}/edit")->assertForbidden();
    $this->actingAs($viewer)->put("/admin/taste/projects/{$project->id}", ['name' => 'Blocked'])->assertForbidden();
    $this->actingAs($viewer)->delete("/admin/taste/projects/{$project->id}")->assertForbidden();
    $this->actingAs($viewer)->post("/admin/taste/projects/{$project->id}/restore")->assertForbidden();
    $this->actingAs($viewer)->post("/admin/taste/projects/{$project->id}/status", ['status' => 'done'])->assertForbidden();
    $this->actingAs($viewer)->get("/admin/taste/projects/{$project->id}/evaluation")->assertForbidden();
    $this->actingAs($viewer)->post("/admin/taste/projects/{$project->id}/sessions/start", [
        'start_mode' => 'blank',
    ])->assertForbidden();
    $this->actingAs($viewer)->post("/admin/taste/projects/{$project->id}/sessions/reset", [
        'reason' => 'No access',
    ])->assertForbidden();

    // Designer can start an evaluation from an earlier project.
    $this->actingAs($designer)
        ->post("/admin/taste/projects/{$project->id}/sessions/start", [
            'start_mode' => 'from_project',
            'start_from_profile_id' => $sourceProfile->id,
        ])
        ->assertRedirect("/admin/taste/projects/{$project->id}/evaluation");

    $session = $project->fresh()?->activeSession;
    expect($session)->not->toBeNull();

    // Viewer still forbidden on conclude / reopen / restore.
    $this->actingAs($viewer)
        ->post("/admin/taste/projects/{$project->id}/sessions/{$session->id}/conclude")
        ->assertForbidden();
    $this->actingAs($viewer)
        ->post("/admin/taste/projects/{$project->id}/sessions/{$session->id}/reopen")
        ->assertForbidden();
    $this->actingAs($viewer)
        ->post("/admin/taste/projects/{$project->id}/sessions/{$session->id}/restore")
        ->assertForbidden();
});
