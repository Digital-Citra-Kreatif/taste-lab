<?php

declare(strict_types=1);

use App\Enums\Taste\AttributeSource;
use App\Enums\Taste\DesignStatus;
use App\Enums\Taste\SessionStartMode;
use App\Enums\Taste\SwipeVerdict;
use App\Models\Taste\Design;
use App\Models\Taste\DesignAttribute;
use App\Models\Taste\EvaluationSession;
use App\Models\Taste\Profile;
use App\Models\Taste\Project;
use App\Models\Taste\Swipe;
use App\Models\User;
use App\Services\Taste\Evaluation\FeatureSpaceBuilder;
use App\Services\Taste\EvaluationSessionService;
use Database\Seeders\TaxonomyV1Seeder;
use Illuminate\Support\Facades\Log;

beforeEach(function (): void {
    $this->seed(TaxonomyV1Seeder::class);
});

it('initializes a blank session with neutral prior, feature space hash, seed, and stratified cold-start round', function () {
    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();

    // Seed 26 published designs across styles + 2 non-published designs that must be excluded.
    $styles = ['minimal', 'editorial', 'swiss_grid', 'brutalist', 'corporate_clean', 'luxury', 'playful', 'techno_futuristic', 'organic_natural', 'retro_vintage', 'maximalist', 'illustrative'];
    foreach (range(0, 25) as $i) {
        $design = Design::factory()->withCaptureAndAttributes()->create([
            'status' => DesignStatus::Published,
            'quality' => ['is_finished_site' => 0.95, 'obstructed' => 0.05, 'is_high_quality' => 0.65 + (($i % 5) * 0.07)],
        ]);
        $style = $styles[$i % count($styles)];
        DesignAttribute::query()->updateOrCreate(
            [
                'design_id' => $design->id,
                'attribute_key' => 'visual_style',
                'taxonomy_version' => 1,
                'source' => AttributeSource::Ai,
            ],
            [
                'capture_id' => $design->current_capture_id,
                'distribution' => [$style => 0.95],
                'value' => $style,
                'confidence' => 0.95,
            ],
        );
    }

    $rejected = Design::factory()->rejected()->withCaptureAndAttributes()->create();
    $review = Design::factory()->inReview()->withCaptureAndAttributes()->create();

    $session = app(EvaluationSessionService::class)->start(
        $project,
        $user,
        SessionStartMode::Blank,
        null,
        $user,
        123456,
    );

    $expectedHash = app(FeatureSpaceBuilder::class)->build(1)->hash();

    expect($session->seed)->toBe(123456)
        ->and($session->feature_space_hash)->toBe($expectedHash)
        ->and($session->round)->toBe(0)
        ->and($session->round_queue)->toHaveCount(12)
        ->and($session->round_queue)->not->toContain($rejected->id, $review->id)
        ->and($session->posterior)->toBeArray()
        ->and($session->posterior['feature_space_hash'])->toBe($expectedHash)
        ->and((float) array_sum($session->posterior['means']))->toBe(0.0)
        ->and((float) $session->convergence['meter'])->toBe(0.0);
});

it('initializes from an earlier project confirmed profile with inflated variance and targeted round', function () {
    $user = User::factory()->create();
    $earlierProject = Project::factory()->for($user, 'owner')->profiled()->create();
    $earlierSession = EvaluationSession::factory()->concluded()->create(['project_id' => $earlierProject->id]);
    $profile = Profile::factory()->confirmed($user)->create([
        'project_id' => $earlierProject->id,
        'session_id' => $earlierSession->id,
        'effective_weights' => [
            'type_primary:serif' => 1.25,
            'visual_style:editorial' => 0.90,
            'ornament_stat_boxes' => -0.80,
        ],
    ]);

    Design::factory()->count(15)->withCaptureAndAttributes()->create(['status' => DesignStatus::Published]);

    $project = Project::factory()->for($user, 'owner')->create();
    config(['taste.evaluation.inherit_variance' => 0.5]);

    $session = app(EvaluationSessionService::class)->start(
        $project,
        $user,
        SessionStartMode::FromProject,
        $profile,
        $user,
        777,
    );

    $featureNames = $session->posterior['feature_names'];
    $means = $session->posterior['means'];
    $variances = $session->posterior['variances'];

    $serifIdx = array_search('type_primary:serif', $featureNames, true);
    $editorialIdx = array_search('visual_style:editorial', $featureNames, true);
    $statBoxIdx = array_search('ornament_stat_boxes', $featureNames, true);

    expect($serifIdx)->not->toBeFalse()
        ->and($means[$serifIdx])->toBe(1.25)
        ->and($variances[$serifIdx])->toBe(0.5)
        ->and($means[$editorialIdx])->toBe(0.90)
        ->and($variances[$editorialIdx])->toBe(0.5)
        ->and($means[$statBoxIdx])->toBe(-0.80)
        ->and($variances[$statBoxIdx])->toBe(0.5)
        ->and($session->round_queue)->toHaveCount(10); // targeted normal-size round, not 24 cold start
});

it('falls back to blank prior and logs warning when earlier project effective_weights is empty', function () {
    Log::spy();

    $user = User::factory()->create();
    $earlierProject = Project::factory()->for($user, 'owner')->profiled()->create();
    $earlierSession = EvaluationSession::factory()->concluded()->create(['project_id' => $earlierProject->id]);
    $emptyProfile = Profile::factory()->confirmed($user)->create([
        'project_id' => $earlierProject->id,
        'session_id' => $earlierSession->id,
        'effective_weights' => [],
    ]);

    Design::factory()->count(12)->withCaptureAndAttributes()->create(['status' => DesignStatus::Published]);

    $project = Project::factory()->for($user, 'owner')->create();
    $session = app(EvaluationSessionService::class)->start(
        $project,
        $user,
        SessionStartMode::FromProject,
        $emptyProfile,
        $user,
        888,
    );

    expect((float) array_sum($session->posterior['means']))->toBe(0.0)
        ->and($session->round_queue)->toHaveCount(12); // cold start used all 12 available designs

    Log::shouldHaveReceived('warning')->atLeast()->once();
});

it('continues the previous session posterior and avoids repeating previously swiped designs', function () {
    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();
    $designs = Design::factory()->count(15)->withCaptureAndAttributes()->create(['status' => DesignStatus::Published]);

    $service = app(EvaluationSessionService::class);
    $s1 = $service->start($project, $user, SessionStartMode::Blank, null, $user, 101);

    // Mutate s1 posterior and record 5 swipes in s1.
    $posterior = $s1->posterior;
    $idx = array_search('visual_style:editorial', $posterior['feature_names'], true);
    $posterior['means'][$idx] = 1.4;
    $posterior['variances'][$idx] = 0.22;
    $s1->update(['posterior' => $posterior]);

    $swipedInS1 = $designs->take(5)->pluck('id')->all();
    foreach ($swipedInS1 as $pos => $designId) {
        Swipe::factory()->create([
            'session_id' => $s1->id,
            'design_id' => $designId,
            'round' => 0,
            'position' => $pos,
            'verdict' => SwipeVerdict::Like,
        ]);
    }

    $s2 = $service->reset($project->fresh(), $user, $user, 'Refine', SessionStartMode::Continue, null, 202);

    $s2Idx = array_search('visual_style:editorial', $s2->posterior['feature_names'], true);

    expect($s2->posterior['means'][$s2Idx])->toBe(1.4)
        ->and($s2->posterior['variances'][$s2Idx])->toBe(0.22)
        ->and($s2->round_queue)->toHaveCount(10)
        ->and(array_intersect($s2->round_queue, $swipedInS1))->toBeEmpty();
});
