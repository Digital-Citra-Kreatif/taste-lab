<?php

declare(strict_types=1);

use App\Enums\Taste\AttributeSource;
use App\Enums\Taste\DesignStatus;
use App\Enums\Taste\EmbeddingKind;
use App\Enums\Taste\SessionStartMode;
use App\Enums\Taste\SwipeVerdict;
use App\Models\Taste\Design;
use App\Models\Taste\DesignAttribute;
use App\Models\Taste\DesignEmbedding;
use App\Models\Taste\Project;
use App\Models\Taste\Swipe;
use App\Models\User;
use App\Services\Taste\EvaluateService;
use App\Services\Taste\EvaluationSessionService;
use App\Support\Taste\EmbeddingVector;
use Database\Seeders\TaxonomyV1Seeder;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->seed(TaxonomyV1Seeder::class);
});

it('builds rounds with pool capping, embedding diversity, confirm cadence, and focus groups', function () {
    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();

    // Small pool cap config to exercise subsampling with 25 designs.
    config([
        'taste.evaluation.candidate_pool_nearest' => 6,
        'taste.evaluation.candidate_pool_random' => 6,
        'taste.evaluation.round_size' => 6,
        'taste.evaluation.round_max_cosine' => 0.90,
        'taste.evaluation.confirm_every' => 4,
    ]);

    $designs = Design::factory()->count(25)->withCaptureAndAttributes()->create(['status' => DesignStatus::Published]);

    // Make designs[0] and designs[1] nearly identical in embedding space (cosine > 0.99).
    $sharedVec = EmbeddingVector::fromArray([1.0, 0.1, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0])->normalized();
    foreach ([$designs[0], $designs[1]] as $dupDesign) {
        DesignEmbedding::query()
            ->where('design_id', $dupDesign->id)
            ->where('kind', EmbeddingKind::Image->value)
            ->update(['vector' => $sharedVec->toBinary()]);
    }

    // Also create a non-published design that must never appear.
    $draft = Design::factory()->pending()->withCaptureAndAttributes()->create();

    $session = app(EvaluationSessionService::class)->start($project, $user, SessionStartMode::Blank, null, $user, 555);
    $evaluate = app(EvaluateService::class);

    $roundIds = $evaluate->buildNextRound($session, focus: ['Type']);

    expect($roundIds)->toHaveCount(6)
        ->and($roundIds)->not->toContain($draft->id)
        ->and(count(array_unique($roundIds)))->toBe(6);

    // Near-duplicate pair cannot both appear in the same round.
    $bothDupesPresent = in_array($designs[0]->id, $roundIds, true) && in_array($designs[1]->id, $roundIds, true);
    expect($bothDupesPresent)->toBeFalse();
});

it('delivers next cards with prefetch, records swipes with predicted_p and compressed posterior_before, enforces idempotency, and supports undo', function () {
    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();

    config([
        'taste.evaluation.cold_start_size' => 4,
        'taste.evaluation.round_size' => 4,
        'taste.selection.hide_source_while_swiping' => true,
        'taste.selection.prefetch_count' => 3,
    ]);

    Design::factory()->count(10)->withCaptureAndAttributes()->create(['status' => DesignStatus::Published]);

    $session = app(EvaluationSessionService::class)->start($project, $user, SessionStartMode::Blank, null, $user, 909);
    $evaluate = app(EvaluateService::class);

    $next = $evaluate->next($session);
    expect($next['round'])->toBe(0)
        ->and($next['current'])->not->toBeNull()
        ->and($next['current']['site_name'])->toBeNull()
        ->and($next['current']['url'])->toBeNull()
        ->and($next['current']['source']['site_name'])->not->toBeNull()
        ->and($next['prefetch'])->toHaveCount(3);

    $firstId = $next['current']['design_id'];
    $initialPosterior = $session->posterior;

    // 1. Record first swipe (Like).
    $res1 = $evaluate->recordSwipe(
        session: $session,
        design: $firstId,
        verdict: SwipeVerdict::Like,
        dwellMs: 2400,
        expanded: true,
        viewedMobile: false,
    );

    /** @var Swipe $swipe1 */
    $swipe1 = $res1['swipe'];
    expect($res1['idempotent'])->toBeFalse()
        ->and($swipe1->predicted_p)->toBeFloat()->toBeGreaterThan(0.0)->toBeLessThan(1.0)
        ->and($swipe1->posterior_before)->toBe($initialPosterior)
        ->and($swipe1->dwell_ms)->toBe(2400)
        ->and($swipe1->expanded)->toBeTrue();

    // Verify posterior_before is stored gzipped in DB.
    $rawBlob = DB::table('taste_swipes')->where('id', $swipe1->id)->value('posterior_before');
    expect(is_string($rawBlob) && str_starts_with($rawBlob, "\x1f\x8b"))->toBeTrue();

    // 2. Duplicate POST with same (session_id, design_id) is idempotent.
    $dupRes = $evaluate->recordSwipe($session, $firstId, SwipeVerdict::Dislike);
    expect($dupRes['idempotent'])->toBeTrue()
        ->and($dupRes['swipe']->id)->toBe($swipe1->id)
        ->and(Swipe::query()->where('session_id', $session->id)->notUndone()->count())->toBe(1);

    // 3. Skip verdict does not change posterior.
    $next2 = $evaluate->next($session->fresh());
    $secondId = $next2['current']['design_id'];
    $posteriorBeforeSkip = $session->fresh()->posterior;

    $skipRes = $evaluate->recordSwipe($session->fresh(), $secondId, SwipeVerdict::Skip);
    expect($skipRes['session']->posterior['means'])->toBe($posteriorBeforeSkip['means'])
        ->and($skipRes['session']->posterior['variances'])->toBe($posteriorBeforeSkip['variances']);

    // 4. Swipe remaining 2 cards of Round 0 to cross into Round 1, then undo the 4th card across the round boundary.
    $thirdId = $evaluate->next($session->fresh())['current']['design_id'];
    $evaluate->recordSwipe($session->fresh(), $thirdId, SwipeVerdict::SuperLike);

    $fourthId = $evaluate->next($session->fresh())['current']['design_id'];
    $posteriorBeforeFourth = $session->fresh()->posterior;
    $fourthRes = $evaluate->recordSwipe($session->fresh(), $fourthId, SwipeVerdict::Dislike);

    expect($fourthRes['round_completed'])->toBeTrue()
        ->and($fourthRes['session']->round)->toBe(1);

    $undoRes = $evaluate->undoLast($fourthRes['session']);
    expect($undoRes['undone_swipe']->id)->toBe($fourthRes['swipe']->id)
        ->and($undoRes['undone_swipe']->fresh()->undone_at)->not->toBeNull()
        ->and($undoRes['session']->round)->toBe(0)
        ->and($undoRes['session']->posterior['means'])->toBe($posteriorBeforeFourth['means'])
        ->and($undoRes['session']->posterior['variances'])->toBe($posteriorBeforeFourth['variances']);

    // After undo across round boundary, next() returns the undone 4th card again.
    $afterUndoNext = $evaluate->next($undoRes['session']);
    expect($afterUndoNext['current']['design_id'])->toBe($fourthId);
});

it('applies chip updates per config and treats Feels dated and Feels generic as no-op updates', function () {
    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();

    $designs = Design::factory()->count(4)->withCaptureAndAttributes()->create(['status' => DesignStatus::Published]);

    // Give designs[0] strong density=5 (encoded +1.0) and high ornament_gradients (0.9 -> +0.4).
    foreach ($designs as $design) {
        DesignAttribute::query()->updateOrCreate(
            ['design_id' => $design->id, 'attribute_key' => 'density', 'taxonomy_version' => 1, 'source' => AttributeSource::Ai],
            ['capture_id' => $design->current_capture_id, 'distribution' => ['5' => 1.0], 'value' => '5'],
        );
        DesignAttribute::query()->updateOrCreate(
            ['design_id' => $design->id, 'attribute_key' => 'type_primary', 'taxonomy_version' => 1, 'source' => AttributeSource::Ai],
            ['capture_id' => $design->current_capture_id, 'distribution' => ['serif' => 1.0], 'value' => 'serif'],
        );
    }

    $evaluate = app(EvaluateService::class);
    $sessionService = app(EvaluationSessionService::class);

    // Session A: Like without chips.
    $sA = $sessionService->start($project, $user, SessionStartMode::Blank, null, $user, 111);
    $resNoChip = $evaluate->recordSwipe($sA, $designs[0], SwipeVerdict::Like);

    // Session B: Like with Typography chip -> boosts type_primary:serif even further.
    $projectB = Project::factory()->for($user, 'owner')->create();
    $sB = $sessionService->start($projectB, $user, SessionStartMode::Blank, null, $user, 111);
    $resTypeChip = $evaluate->recordSwipe($sB, $designs[0], SwipeVerdict::Like, chips: ['Typography']);

    $serifIdx = array_search('type_primary:serif', $sA->posterior['feature_names'], true);
    $densityIdx = array_search('density', $sA->posterior['feature_names'], true);

    expect($resTypeChip['session']->posterior['means'][$serifIdx])
        ->toBeGreaterThan($resNoChip['session']->posterior['means'][$serifIdx]);

    // Session C: Like with "Too busy" -> applies negative update on density / Detail even on a Like!
    $projectC = Project::factory()->for($user, 'owner')->create();
    $sC = $sessionService->start($projectC, $user, SessionStartMode::Blank, null, $user, 111);
    $resTooBusy = $evaluate->recordSwipe($sC, $designs[0], SwipeVerdict::Like, chips: ['Too busy']);

    expect($resTooBusy['session']->posterior['means'][$densityIdx])
        ->toBeLessThan($resNoChip['session']->posterior['means'][$densityIdx]);

    // Session D: "Feels dated" + "Feels generic" stored on swipe, zero difference vs no-chip swipe.
    $projectD = Project::factory()->for($user, 'owner')->create();
    $sD = $sessionService->start($projectD, $user, SessionStartMode::Blank, null, $user, 111);
    $resNoOpChips = $evaluate->recordSwipe($sD, $designs[0], SwipeVerdict::Like, chips: ['Feels dated', 'Feels generic']);

    expect($resNoOpChips['swipe']->chips)->toBe(['Feels dated', 'Feels generic'])
        ->and($resNoOpChips['session']->posterior['means'])->toBe($resNoChip['session']->posterior['means']);
});
