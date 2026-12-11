<?php

declare(strict_types=1);

use App\Enums\Taste\AttributeSource;
use App\Enums\Taste\DesignStatus;
use App\Enums\Taste\ProfileStatus;
use App\Enums\Taste\ProjectStatus;
use App\Enums\Taste\SessionStartMode;
use App\Enums\Taste\SessionStatus;
use App\Enums\Taste\SwipeVerdict;
use App\Jobs\Taste\GenerateProfileJob;
use App\Models\Taste\Design;
use App\Models\Taste\DesignAttribute;
use App\Models\Taste\DesignCapture;
use App\Models\Taste\EvaluationSession;
use App\Models\Taste\Profile;
use App\Models\Taste\Project;
use App\Models\Taste\Swipe;
use App\Models\User;
use App\Services\Taste\Evaluation\FeatureSpaceBuilder;
use App\Services\Taste\EvaluationSessionService;
use App\Services\Taste\Profile\ProfileWriterService;
use Database\Seeders\TaxonomyV1Seeder;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use TasteLab\PreferenceEngine\Model\Posterior;

function boardUser(string $role): User
{
    $user = User::factory()->create();
    $user->assignRole($role);

    return $user;
}

function seedProjectWithProfile(User $owner): array
{
    $space = app(FeatureSpaceBuilder::class)->build(1);
    $base = Posterior::initial($space);
    $means = $base->means;
    $variances = $base->variances;

    $set = static function (string $feature, float $mean, float $var) use ($base, &$means, &$variances): void {
        $idx = $base->indexOf($feature);
        if ($idx !== null) {
            $means[$idx] = $mean;
            $variances[$idx] = $var;
        }
    };

    $set('type_primary:serif', 1.60, 0.08);
    $set('visual_style:editorial', 1.40, 0.09);
    $set('ornament_stat_boxes', -1.30, 0.09);
    $set('corners', 0.02, 0.25);
    $set('density', -0.20, 0.70);

    $posterior = new Posterior($means, $variances, $base->featureNames, $base->featureSpaceHash);

    $project = Project::factory()->for($owner, 'owner')->create([
        'status' => ProjectStatus::Evaluating,
    ]);
    $session = EvaluationSession::factory()->concluded()->create([
        'project_id' => $project->id,
        'taxonomy_version' => 1,
        'feature_space_hash' => $space->hash(),
        'posterior' => $posterior->toArray(),
        'seed' => 555,
    ]);
    $project->update(['active_session_id' => $session->id]);

    $designs = [];
    for ($i = 0; $i < 12; $i++) {
        $design = Design::factory()->create([
            'status' => DesignStatus::Published,
            'site_name' => "Board Design {$i}",
        ]);
        $capture = DesignCapture::factory()->create(['design_id' => $design->id]);
        $design->update(['current_capture_id' => $capture->id]);
        DesignAttribute::factory()->create([
            'design_id' => $design->id,
            'capture_id' => $capture->id,
            'attribute_key' => 'type_primary',
            'value' => $i < 4 ? 'serif' : 'sans',
            'distribution' => $i < 4 ? ['serif' => 0.92, 'sans' => 0.08] : ['sans' => 0.92, 'serif' => 0.08],
            'taxonomy_version' => 1,
            'source' => AttributeSource::Ai,
        ]);
        $designs[] = $design;
    }

    Swipe::factory()->create([
        'session_id' => $session->id,
        'design_id' => $designs[0]->id,
        'round' => 0,
        'position' => 0,
        'verdict' => SwipeVerdict::SuperLike,
        'comment' => 'Great serif framing.',
        'predicted_p' => 0.85,
    ]);
    Swipe::factory()->create([
        'session_id' => $session->id,
        'design_id' => $designs[1]->id,
        'round' => 0,
        'position' => 1,
        'verdict' => SwipeVerdict::Like,
        'predicted_p' => 0.78,
    ]);
    Swipe::factory()->create([
        'session_id' => $session->id,
        'design_id' => $designs[2]->id,
        'round' => 0,
        'position' => 2,
        'verdict' => SwipeVerdict::Dislike,
        'predicted_p' => 0.22,
    ]);

    $profile = Profile::factory()->create([
        'project_id' => $project->id,
        'session_id' => $session->id,
        'version' => 1,
        'status' => ProfileStatus::Draft,
        'export' => [
            'likes' => [
                ['attribute' => 'type_primary', 'value' => 'serif', 'strength' => 0.80, 'confidence' => 0.94, 'mean' => 1.60, 'variance' => 0.08, 'settled' => true],
                ['attribute' => 'visual_style', 'value' => 'editorial', 'strength' => 0.70, 'confidence' => 0.91, 'mean' => 1.40, 'variance' => 0.09, 'settled' => true],
            ],
            'dislikes' => [
                ['attribute' => 'ornament_stat_boxes', 'value' => 'yes', 'strength' => 0.65, 'confidence' => 0.90, 'mean' => -1.30, 'variance' => 0.09, 'settled' => true],
            ],
            'neutral' => [
                ['attribute' => 'corners', 'confidence' => 0.98, 'note' => 'Neutral corners.'],
            ],
            'unclear' => [
                ['attribute' => 'density', 'confidence' => 0.59, 'note' => 'Mixed density signals.'],
            ],
        ],
        'writer_output' => [
            'summary' => 'Editorial serif preference.',
            'directions' => [['name' => 'Warm Editorial', 'share' => 1.0]],
            'likes' => [
                ['attribute' => 'type_primary', 'value' => 'serif', 'strength' => 0.80, 'confidence' => 0.94, 'why' => 'Loved editorial serifs.', 'evidence' => [$designs[0]->id]],
            ],
            'dislikes' => [
                ['attribute' => 'ornament_stat_boxes', 'value' => 'yes', 'strength' => 0.65, 'confidence' => 0.90, 'why' => 'Avoided stat boxes.', 'evidence' => [$designs[2]->id]],
            ],
            'neutral' => [['attribute' => 'corners', 'note' => 'Corners neutral.']],
            'unclear' => [['attribute' => 'density', 'note' => 'Density unclear.']],
            'tensions' => [],
            'tokens_direction' => ['type' => 'Serif', 'palette' => 'Warm', 'spacing' => 'Airy', 'radius' => 'Sharp', 'imagery' => 'Photo'],
            'do' => ['Use editorial serifs'],
            'dont' => ['Avoid stat boxes'],
            'narrative_md' => 'Original generated narrative.',
        ],
        'narrative_md' => 'Original generated narrative.',
        'narrative_edited' => false,
        'overrides' => [],
        'effective_weights' => [
            'type_primary:serif' => 1.60,
            'visual_style:editorial' => 1.40,
            'ornament_stat_boxes' => -1.30,
        ],
    ]);

    return compact('project', 'session', 'profile', 'designs');
}

beforeEach(function (): void {
    $this->seed(TaxonomyV1Seeder::class);
    config([
        'taste.providers.openrouter.key' => 'or-test-key',
        'taste.providers.openrouter.url' => 'https://openrouter.test/api/v1',
    ]);
});

it('renders the review board with columns, moodboard, unclear list, narrative, and enforces viewer read-only permissions', function (): void {
    $designer = boardUser('designer');
    $viewer = boardUser('viewer');
    $ctx = seedProjectWithProfile($designer);
    $project = $ctx['project'];
    $profile = $ctx['profile'];

    // Designer and viewer can view the review board.
    $this->actingAs($designer)
        ->get("/admin/taste/projects/{$project->id}/profile")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Taste/Projects/Profile', false)
            ->where('canManage', true)
            ->where('profile.id', $profile->id)
            ->has('profile.columns.like', 2)
            ->has('profile.columns.neutral', 1)
            ->has('profile.columns.dislike', 1)
            ->has('profile.unclear', 1)
            ->has('profile.moodboard.liked', 2));

    $this->actingAs($viewer)
        ->get("/admin/taste/projects/{$project->id}/profile")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Taste/Projects/Profile', false)
            ->where('canManage', false)
            ->where('profile.id', $profile->id));

    // Viewer is forbidden from ALL mutating review board actions.
    $this->actingAs($viewer)
        ->put("/admin/taste/projects/{$project->id}/profiles/{$profile->id}/overrides", [
            'feature' => 'density',
            'direction' => 'like',
            'strength' => 1.2,
        ])->assertForbidden();

    $this->actingAs($viewer)
        ->delete("/admin/taste/projects/{$project->id}/profiles/{$profile->id}/overrides/density")
        ->assertForbidden();

    $this->actingAs($viewer)
        ->put("/admin/taste/projects/{$project->id}/profiles/{$profile->id}/moodboard", [
            'design_id' => $ctx['designs'][0]->id,
            'action' => 'pin',
        ])->assertForbidden();

    $this->actingAs($viewer)
        ->put("/admin/taste/projects/{$project->id}/profiles/{$profile->id}/narrative", [
            'narrative_md' => 'Blocked edit',
        ])->assertForbidden();

    $this->actingAs($viewer)
        ->put("/admin/taste/projects/{$project->id}/profiles/{$profile->id}/notes", [
            'notes' => 'Blocked notes',
        ])->assertForbidden();

    $this->actingAs($viewer)
        ->post("/admin/taste/projects/{$project->id}/profiles/{$profile->id}/regenerate")
        ->assertForbidden();

    $this->actingAs($viewer)
        ->post("/admin/taste/projects/{$project->id}/profiles/{$profile->id}/refine")
        ->assertForbidden();

    $this->actingAs($viewer)
        ->post("/admin/taste/projects/{$project->id}/profiles/{$profile->id}/confirm")
        ->assertForbidden();

    $this->actingAs($viewer)
        ->post("/admin/taste/projects/{$project->id}/profiles/{$profile->id}/branch")
        ->assertForbidden();

    $this->actingAs($viewer)
        ->post("/admin/taste/projects/{$project->id}/profile/generate")
        ->assertForbidden();
});

it('supports overrides, moodboard pins/exclusions, narrative edit with regenerate prompt protection, and notes', function (): void {
    $designer = boardUser('designer');
    $ctx = seedProjectWithProfile($designer);
    $project = $ctx['project'];
    $profile = $ctx['profile'];

    // 1. Move density to Like with strength 1.5, and move visual_style:editorial to Neutral.
    $this->actingAs($designer)
        ->put("/admin/taste/projects/{$project->id}/profiles/{$profile->id}/overrides", [
            'feature' => 'density',
            'direction' => 'like',
            'strength' => 1.5,
        ])
        ->assertRedirect("/admin/taste/projects/{$project->id}/profiles/{$profile->id}");

    $this->actingAs($designer)
        ->put("/admin/taste/projects/{$project->id}/profiles/{$profile->id}/overrides", [
            'feature' => 'visual_style:editorial',
            'direction' => 'neutral',
        ])
        ->assertRedirect("/admin/taste/projects/{$project->id}/profiles/{$profile->id}");

    $profile->refresh();
    expect((float) $profile->effective_weights['density'])->toBe(1.5)
        ->and((float) $profile->effective_weights['visual_style:editorial'])->toBe(0.0)
        ->and($profile->overrides['density']['direction'])->toBe('like')
        ->and($profile->overrides['visual_style:editorial']['direction'])->toBe('neutral');

    // Reset override restores posterior mean.
    $this->actingAs($designer)
        ->delete("/admin/taste/projects/{$project->id}/profiles/{$profile->id}/overrides/visual_style:editorial")
        ->assertRedirect("/admin/taste/projects/{$project->id}/profiles/{$profile->id}");

    $profile->refresh();
    expect($profile->effective_weights['visual_style:editorial'])->toBe(1.4)
        ->and($profile->overrides)->not->toHaveKey('visual_style:editorial');

    // 2. Moodboard pin & exclude (posterior untouched).
    $posteriorBeforeMoodboard = $ctx['session']->fresh()->posterior;

    $this->actingAs($designer)
        ->put("/admin/taste/projects/{$project->id}/profiles/{$profile->id}/moodboard", [
            'design_id' => $ctx['designs'][0]->id,
            'action' => 'pin',
        ])
        ->assertRedirect("/admin/taste/projects/{$project->id}/profiles/{$profile->id}");

    $this->actingAs($designer)
        ->put("/admin/taste/projects/{$project->id}/profiles/{$profile->id}/moodboard", [
            'design_id' => $ctx['designs'][1]->id,
            'action' => 'exclude',
        ])
        ->assertRedirect("/admin/taste/projects/{$project->id}/profiles/{$profile->id}");

    $profile->refresh();
    expect($profile->pinned_design_ids)->toBe([$ctx['designs'][0]->id])
        ->and($profile->excluded_design_ids)->toBe([$ctx['designs'][1]->id])
        ->and($ctx['session']->fresh()->posterior)->toBe($posteriorBeforeMoodboard);

    // 3. Edit narrative and notes.
    $this->actingAs($designer)
        ->put("/admin/taste/projects/{$project->id}/profiles/{$profile->id}/narrative", [
            'narrative_md' => 'Designer-edited bespoke narrative.',
        ])
        ->assertRedirect("/admin/taste/projects/{$project->id}/profiles/{$profile->id}");

    $this->actingAs($designer)
        ->put("/admin/taste/projects/{$project->id}/profiles/{$profile->id}/notes", [
            'notes' => 'Client prefers lighter headings on mobile.',
        ])
        ->assertRedirect("/admin/taste/projects/{$project->id}/profiles/{$profile->id}");

    $profile->refresh();
    expect($profile->narrative_edited)->toBeTrue()
        ->and($profile->narrative_md)->toBe('Designer-edited bespoke narrative.')
        ->and($profile->notes)->toBe('Client prefers lighter headings on mobile.');

    // 4. Regenerate with replace_narrative=false preserves edited narrative; replace_narrative=true replaces it.
    $regenPayload = [
        'summary' => 'Regenerated summary after density override.',
        'directions' => [['name' => 'Warm Editorial', 'share' => 1.0]],
        'likes' => [
            ['attribute' => 'type_primary', 'value' => 'serif', 'strength' => 0.80, 'confidence' => 0.94, 'why' => 'Serifs.', 'evidence' => [$ctx['designs'][0]->id]],
        ],
        'dislikes' => [
            ['attribute' => 'ornament_stat_boxes', 'value' => 'yes', 'strength' => 0.65, 'confidence' => 0.90, 'why' => 'No stat boxes.', 'evidence' => [$ctx['designs'][2]->id]],
        ],
        'neutral' => [['attribute' => 'corners', 'note' => 'Neutral.']],
        'unclear' => [],
        'tensions' => [],
        'tokens_direction' => ['type' => 'Serif', 'palette' => 'Warm', 'spacing' => 'Airy', 'radius' => 'Sharp', 'imagery' => 'Photo'],
        'do' => ['Keep typography bold'],
        'dont' => ['No stat boxes'],
        'narrative_md' => 'Freshly regenerated AI narrative.',
    ];

    Http::fake([
        '*' => Http::response([
            'model' => 'anthropic/claude-sonnet-5.5',
            'choices' => [['message' => ['role' => 'assistant', 'content' => json_encode($regenPayload)], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => 400, 'completion_tokens' => 200, 'cost' => 0.005],
        ], 200),
    ]);

    $this->actingAs($designer)
        ->post("/admin/taste/projects/{$project->id}/profiles/{$profile->id}/regenerate", [
            'replace_narrative' => false,
        ])
        ->assertRedirect("/admin/taste/projects/{$project->id}/profiles/{$profile->id}");

    $profile->refresh();
    expect($profile->writer_output['summary'])->toBe('Regenerated summary after density override.')
        ->and($profile->narrative_md)->toBe('Designer-edited bespoke narrative.')
        ->and($profile->narrative_edited)->toBeTrue();

    $this->actingAs($designer)
        ->post("/admin/taste/projects/{$project->id}/profiles/{$profile->id}/regenerate", [
            'replace_narrative' => true,
        ])
        ->assertRedirect("/admin/taste/projects/{$project->id}/profiles/{$profile->id}");

    $profile->refresh();
    expect($profile->narrative_md)->toBe('Freshly regenerated AI narrative.')
        ->and($profile->narrative_edited)->toBeFalse();
});

it('refines with more swipes on unclear and moved attributes, keeps overrides, and preserves them in the next profile version', function (): void {
    $designer = boardUser('designer');
    $ctx = seedProjectWithProfile($designer);
    $project = $ctx['project'];
    $profile = $ctx['profile'];

    // Move corners (neutral) -> like so overrides contain 'corners', while 'density' is unclear.
    $this->actingAs($designer)
        ->put("/admin/taste/projects/{$project->id}/profiles/{$profile->id}/overrides", [
            'feature' => 'corners',
            'direction' => 'like',
            'strength' => 1.1,
        ])
        ->assertRedirect("/admin/taste/projects/{$project->id}/profiles/{$profile->id}");

    $previousRound = $ctx['session']->round;
    $this->actingAs($designer)
        ->post("/admin/taste/projects/{$project->id}/profiles/{$profile->id}/refine")
        ->assertRedirect("/admin/taste/projects/{$project->id}/swipe");

    $session = $ctx['session']->fresh();
    expect($session->status)->toBe(SessionStatus::Running)
        ->and($session->round)->toBe($previousRound + 1)
        ->and($session->round_queue)->not->toBeEmpty();

    // Conclude again and run GenerateProfileJob -> v2 keeps overrides from v1!
    $session->update(['status' => SessionStatus::Concluded, 'concluded_at' => now()]);

    $v2Payload = $profile->writer_output;
    $v2Payload['summary'] = 'Refined v2 summary.';
    Http::fake([
        '*' => Http::response([
            'model' => 'anthropic/claude-sonnet-5.5',
            'choices' => [['message' => ['role' => 'assistant', 'content' => json_encode($v2Payload)], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => 400, 'completion_tokens' => 200, 'cost' => 0.005],
        ], 200),
    ]);

    app(GenerateProfileJob::class, ['sessionId' => $session->id, 'projectId' => $project->id])
        ->handle(app(ProfileWriterService::class));

    $v2 = Profile::query()
        ->where('project_id', $project->id)
        ->where('version', 2)
        ->firstOrFail();

    expect($v2->overrides)->toHaveKey('corners')
        ->and($v2->effective_weights['corners'])->toBe(1.1);
});

it('confirms a profile, transitions project to profiled, creates copy-on-write versions after confirm, and renders a diff', function (): void {
    $designer = boardUser('designer');
    $ctx = seedProjectWithProfile($designer);
    $project = $ctx['project'];
    $v1 = $ctx['profile'];

    // Confirm v1.
    $this->actingAs($designer)
        ->post("/admin/taste/projects/{$project->id}/profiles/{$v1->id}/confirm")
        ->assertRedirect("/admin/taste/projects/{$project->id}/profiles/{$v1->id}");

    $v1->refresh();
    $project->refresh();

    expect($v1->status)->toBe(ProfileStatus::Confirmed)
        ->and($v1->confirmed_by)->toBe($designer->id)
        ->and($v1->confirmed_at)->not->toBeNull()
        ->and($project->confirmed_profile_id)->toBe($v1->id)
        ->and($project->status)->toBe(ProjectStatus::Profiled);

    // Editing confirmed v1 triggers copy-on-write -> creates v2 draft, leaving v1 untouched.
    $response = $this->actingAs($designer)
        ->put("/admin/taste/projects/{$project->id}/profiles/{$v1->id}/overrides", [
            'feature' => 'type_primary:serif',
            'direction' => 'dislike',
            'strength' => 1.2,
        ]);

    $v2 = Profile::query()->where('project_id', $project->id)->where('version', 2)->firstOrFail();
    $response->assertRedirect("/admin/taste/projects/{$project->id}/profiles/{$v2->id}");

    $v1->refresh();
    expect($v1->status)->toBe(ProfileStatus::Confirmed)
        ->and($v1->overrides)->toBe([])
        ->and($v2->status)->toBe(ProfileStatus::Draft)
        ->and($v2->effective_weights['type_primary:serif'])->toBe(-1.2);

    // Viewing v2 includes diffAgainstConfirmed comparing v2 vs confirmed v1.
    $this->actingAs($designer)
        ->get("/admin/taste/projects/{$project->id}/profiles/{$v2->id}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Taste/Projects/Profile', false)
            ->where('profile.id', $v2->id)
            ->where('confirmedProfileVersion', 1)
            ->where('diffAgainstConfirmed.has_changes', true)
            ->where('diffAgainstConfirmed.baseline_version', 1)
            ->where('diffAgainstConfirmed.candidate_version', 2));

    // Confirming v2 supersedes v1 and updates project.confirmed_profile_id to v2.
    $this->actingAs($designer)
        ->post("/admin/taste/projects/{$project->id}/profiles/{$v2->id}/confirm")
        ->assertRedirect("/admin/taste/projects/{$project->id}/profiles/{$v2->id}");

    expect($v1->fresh()->status)->toBe(ProfileStatus::Superseded)
        ->and($v2->fresh()->status)->toBe(ProfileStatus::Confirmed)
        ->and($project->fresh()->confirmed_profile_id)->toBe($v2->id);

    // Starting a new project from confirmed v2 inherits v2's overridden effective_weights!
    $newProject = Project::factory()->for($designer, 'owner')->create();
    $inheritedSession = app(EvaluationSessionService::class)->start(
        $newProject,
        $designer,
        SessionStartMode::FromProject,
        $v2->fresh(),
        $designer,
        999,
    );
    $serifIdx = array_search('type_primary:serif', $inheritedSession->posterior['feature_names'], true);
    expect($serifIdx)->not->toBeFalse()
        ->and((float) $inheritedSession->posterior['means'][$serifIdx])->toBe(-1.2)
        ->and((float) $inheritedSession->posterior['variances'][$serifIdx])->toBe(0.5);
});
