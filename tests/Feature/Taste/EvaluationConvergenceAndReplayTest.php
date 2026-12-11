<?php

declare(strict_types=1);

use App\Enums\Taste\AttributeSource;
use App\Enums\Taste\DesignStatus;
use App\Enums\Taste\SessionStartMode;
use App\Enums\Taste\SessionStatus;
use App\Enums\Taste\SwipeVerdict;
use App\Events\Taste\SessionConcluded;
use App\Exceptions\Taste\InvalidLifecycleTransitionException;
use App\Jobs\Taste\ParseSwipeCommentJob;
use App\Models\Taste\Design;
use App\Models\Taste\DesignAttribute;
use App\Models\Taste\Project;
use App\Models\User;
use App\Services\Taste\EffectiveProfileService;
use App\Services\Taste\EvaluateService;
use App\Services\Taste\Evaluation\DesignItemLoader;
use App\Services\Taste\Evaluation\EngineSettingsFactory;
use App\Services\Taste\Evaluation\FeatureSpaceBuilder;
use App\Services\Taste\Evaluation\PosteriorCodec;
use App\Services\Taste\EvaluationSessionService;
use Database\Seeders\TaxonomyV1Seeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use TasteLab\Decisions\Facades\Decisions;
use TasteLab\PreferenceEngine\Model\Posterior;
use TasteLab\PreferenceEngine\Model\PreferenceModel;
use TasteLab\PreferenceEngine\Model\SwipeObservation;
use TasteLab\PreferenceEngine\Model\Verdict;

beforeEach(function (): void {
    $this->seed(TaxonomyV1Seeder::class);
    Decisions::clearFake();
});

afterEach(function (): void {
    Decisions::clearFake();
});

it('concludes on convergence, fires SessionConcluded, supports keepGoing, and enforces min_swipes on finish', function () {
    Event::fake([SessionConcluded::class]);

    config([
        'taste.evaluation.min_swipes' => 6,
        'taste.evaluation.max_swipes' => 12,
        'taste.evaluation.rolling_accuracy_window' => 6,
        'taste.evaluation.settled_confidence' => 0.70,
        'taste.evaluation.export_confidence_threshold' => 0.70,
        'taste.evaluation.settled_share' => 0.50,
        'taste.evaluation.min_accuracy' => 0.65,
        'taste.evaluation.like_weight' => 2.0,
        'taste.evaluation.dislike_weight' => 2.0,
        'taste.evaluation.cold_start_size' => 8,
        'taste.evaluation.round_size' => 4,
    ]);

    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();

    // Create 14 designs split cleanly into two distinct archetypes so the model learns and converges quickly.
    $likedDesigns = Design::factory()->count(8)->withCaptureAndAttributes()->create(['status' => DesignStatus::Published]);
    $dislikedDesigns = Design::factory()->count(8)->withCaptureAndAttributes()->create(['status' => DesignStatus::Published]);

    $setCore = function (Design $design, array $choices, int $score): void {
        foreach ($choices as $key => $opt) {
            DesignAttribute::query()->updateOrCreate(
                ['design_id' => $design->id, 'attribute_key' => $key, 'taxonomy_version' => 1, 'source' => AttributeSource::Ai],
                ['capture_id' => $design->current_capture_id, 'distribution' => [$opt => 1.0], 'value' => $opt],
            );
        }
        foreach (['density', 'color_temperature', 'type_scale'] as $scoreKey) {
            DesignAttribute::query()->updateOrCreate(
                ['design_id' => $design->id, 'attribute_key' => $scoreKey, 'taxonomy_version' => 1, 'source' => AttributeSource::Ai],
                ['capture_id' => $design->current_capture_id, 'distribution' => [(string) $score => 1.0], 'value' => (string) $score],
            );
        }
    };

    foreach ($likedDesigns as $d) {
        $setCore($d, [
            'visual_style' => 'editorial',
            'layout' => 'asymmetric_broken_grid',
            'color_mode' => 'light',
            'type_primary' => 'serif',
            'imagery' => 'photography',
        ], 5);
    }
    foreach ($dislikedDesigns as $d) {
        $setCore($d, [
            'visual_style' => 'brutalist',
            'layout' => 'bento_cards',
            'color_mode' => 'dark',
            'type_primary' => 'mono',
            'imagery' => '3d_render',
        ], 1);
    }

    $session = app(EvaluationSessionService::class)->start($project, $user, SessionStartMode::Blank, null, $user, 4242);
    $evaluate = app(EvaluateService::class);

    // Cannot finish early before min_swipes.
    expect(fn () => $evaluate->finish($session, $user))
        ->toThrow(InvalidLifecycleTransitionException::class);

    // Swipe alternating liked and disliked archetypes until convergence concludes the session.
    $concludedAt = null;
    for ($i = 0; $i < 12; $i++) {
        $d = ($i % 2 === 0) ? $likedDesigns[(int) floor($i / 2)] : $dislikedDesigns[(int) floor($i / 2)];
        $verdict = ($i % 2 === 0) ? SwipeVerdict::SuperLike : SwipeVerdict::Dislike;
        $res = $evaluate->recordSwipe($session->fresh(), $d, $verdict, actor: $user);

        if ($res['concluded']) {
            $concludedAt = $i + 1;
            $session = $res['session'];

            break;
        }
    }

    expect($concludedAt)->not->toBeNull()
        ->and($session->status)->toBe(SessionStatus::Concluded)
        ->and($session->concluded_at)->not->toBeNull();

    Event::assertDispatched(SessionConcluded::class, fn (SessionConcluded $event): bool => $event->session->is($session));

    // Summary exposes top settled likes, unclear groups, and 3-5 interstitial chips.
    $summary = $evaluate->summary($session);
    expect($summary['likes'])->not->toBeEmpty()
        ->and($summary['chips'])->not->toBeEmpty()
        ->and(count($summary['chips']))->toBeLessThanOrEqual(5)
        ->and($summary)->toHaveKeys(['likes', 'dislikes', 'unclear', 'unclear_groups', 'chips', 'convergence']);

    // Keep going reopens the session and queues a new round without immediately concluding on swipe 1.
    $reopened = $evaluate->keepGoing($session, $user);
    expect($reopened->status)->toBe(SessionStatus::Running)
        ->and($reopened->concluded_at)->toBeNull()
        ->and($reopened->round_queue)->not->toBeEmpty();

    $extraCardId = $evaluate->next($reopened)['current']['design_id'];
    $extraRes = $evaluate->recordSwipe($reopened, $extraCardId, SwipeVerdict::Like, actor: $user);
    expect($extraRes['concluded'])->toBeFalse();
});

it('concludes at max_swipes cap and supports manual finish after min_swipes', function () {
    Event::fake([SessionConcluded::class]);

    config([
        'taste.evaluation.min_swipes' => 3,
        'taste.evaluation.max_swipes' => 5,
        'taste.evaluation.settled_confidence' => 0.9999, // prevent convergence before cap
        'taste.evaluation.cold_start_size' => 6,
    ]);

    $user = User::factory()->create();
    $projectA = Project::factory()->for($user, 'owner')->create();
    $designs = Design::factory()->count(8)->withCaptureAndAttributes()->create(['status' => DesignStatus::Published]);

    $sessionA = app(EvaluationSessionService::class)->start($projectA, $user, SessionStartMode::Blank, null, $user, 100);
    $evaluate = app(EvaluateService::class);

    // Manual finish after 3 non-skip swipes succeeds.
    for ($i = 0; $i < 3; $i++) {
        $evaluate->recordSwipe($sessionA->fresh(), $designs[$i], SwipeVerdict::Like, actor: $user);
    }

    $finished = $evaluate->finish($sessionA->fresh(), $user);
    expect($finished->status)->toBe(SessionStatus::Concluded);

    // Cap at 5 total swipes concludes automatically.
    $projectB = Project::factory()->for($user, 'owner')->create();
    $sessionB = app(EvaluationSessionService::class)->start($projectB, $user, SessionStartMode::Blank, null, $user, 101);

    for ($i = 0; $i < 5; $i++) {
        $res = $evaluate->recordSwipe($sessionB->fresh(), $designs[$i], SwipeVerdict::Like, actor: $user);
    }

    expect($res['concluded'])->toBeTrue()
        ->and($res['session']->status)->toBe(SessionStatus::Concluded)
        ->and($res['session']->convergence['capped'])->toBeTrue();
});

it('replays a session via taste:session:replay matching the live posterior and is deterministic with the same seed', function () {
    Event::fake([SessionConcluded::class]);

    Decisions::fake([
        '*' => Decisions::response([
            'group_style' => Decisions::choiceAnswer('praises', ['praises' => 0.88, 'criticizes' => 0.04, 'not_mentioned' => 0.08]),
            'group_layout' => Decisions::choiceAnswer('not_mentioned', ['praises' => 0.05, 'criticizes' => 0.05, 'not_mentioned' => 0.90]),
            'group_colour' => Decisions::choiceAnswer('not_mentioned', ['praises' => 0.05, 'criticizes' => 0.05, 'not_mentioned' => 0.90]),
            'group_type' => Decisions::choiceAnswer('criticizes', ['praises' => 0.04, 'criticizes' => 0.86, 'not_mentioned' => 0.10]),
            'group_imagery' => Decisions::choiceAnswer('not_mentioned', ['praises' => 0.05, 'criticizes' => 0.05, 'not_mentioned' => 0.90]),
            'group_shape' => Decisions::choiceAnswer('not_mentioned', ['praises' => 0.05, 'criticizes' => 0.05, 'not_mentioned' => 0.90]),
            'group_detail' => Decisions::choiceAnswer('not_mentioned', ['praises' => 0.05, 'criticizes' => 0.05, 'not_mentioned' => 0.90]),
            'group_mood' => Decisions::choiceAnswer('not_mentioned', ['praises' => 0.05, 'criticizes' => 0.05, 'not_mentioned' => 0.90]),
            'is_actionable_feedback' => Decisions::noulAnswer(0.92),
        ]),
    ]);

    config([
        'taste.evaluation.cold_start_size' => 6,
        'taste.evaluation.round_size' => 4,
        'taste.evaluation.min_swipes' => 5,
    ]);

    $user = User::factory()->create();
    Design::factory()->count(14)->withCaptureAndAttributes()->create(['status' => DesignStatus::Published]);

    $sessionService = app(EvaluationSessionService::class);
    $evaluate = app(EvaluateService::class);

    $assertPosteriorsMatch = function (array $expected, array $actual): void {
        expect($actual['feature_space_hash'])->toBe($expected['feature_space_hash'])
            ->and($actual['feature_names'])->toBe($expected['feature_names']);

        foreach ($expected['means'] as $i => $mean) {
            expect($actual['means'][$i])->toEqualWithDelta($mean, 1e-12);
            expect($actual['variances'][$i])->toEqualWithDelta($expected['variances'][$i], 1e-12);
        }
    };

    $runSession = function (int $seed) use ($user, $sessionService, $evaluate): array {
        $project = Project::factory()->for($user, 'owner')->create();
        $session = $sessionService->start($project, $user, SessionStartMode::Blank, null, $user, $seed);

        $round0 = $session->round_queue;
        $c0 = $evaluate->next($session)['current']['design_id'];
        $evaluate->recordSwipe($session->fresh(), $c0, SwipeVerdict::Like, chips: ['Layout']);

        $c1 = $evaluate->next($session->fresh())['current']['design_id'];
        $evaluate->recordSwipe($session->fresh(), $c1, SwipeVerdict::SuperLike, comment: 'Great style, weak type');

        $c2 = $evaluate->next($session->fresh())['current']['design_id'];
        $evaluate->recordSwipe($session->fresh(), $c2, SwipeVerdict::Skip);

        $c3 = $evaluate->next($session->fresh())['current']['design_id'];
        $evaluate->recordSwipe($session->fresh(), $c3, SwipeVerdict::Dislike, chips: ['Too busy']);
        $evaluate->undoLast($session->fresh()); // undo c3 inside round 0
        $evaluate->recordSwipe($session->fresh(), $c3, SwipeVerdict::Like, chips: ['Too plain']);

        $c4 = $evaluate->next($session->fresh())['current']['design_id'];
        $evaluate->recordSwipe($session->fresh(), $c4, SwipeVerdict::Dislike);

        // Completing c5 ends Round 0 -> triggers Round 0 batch refit and builds Round 1.
        $c5 = $evaluate->next($session->fresh())['current']['design_id'];
        $r0End = $evaluate->recordSwipe($session->fresh(), $c5, SwipeVerdict::Like);
        expect($r0End['round_completed'])->toBeTrue();
        $round0Refitted = $r0End['session']->posterior;

        // First swipe of Round 1, then undo it -> must restore Round 0 refitted posterior exactly!
        $c6 = $evaluate->next($session->fresh())['current']['design_id'];
        $evaluate->recordSwipe($session->fresh(), $c6, SwipeVerdict::Dislike);
        $undoneR1 = $evaluate->undoLast($session->fresh());
        expect($undoneR1['session']->round)->toBe(1)
            ->and($undoneR1['session']->posterior)->toBe($round0Refitted);

        // Re-swipe c6 and finish early -> triggers conclusion refit.
        $evaluate->recordSwipe($session->fresh(), $c6, SwipeVerdict::Like, chips: ['Typography']);
        $concluded = $evaluate->finish($session->fresh(), $user);

        // Reopen with keepGoing and record one more swipe in Round 2.
        $reopened = $evaluate->keepGoing($concluded, $user);
        $c7 = $evaluate->next($reopened)['current']['design_id'];
        $evaluate->recordSwipe($reopened, $c7, SwipeVerdict::Dislike);

        $fresh = $session->fresh();

        return [
            'session' => $fresh,
            'round0' => $round0,
            'round1' => $r0End['session']->round_queue,
            'round0_refitted' => $round0Refitted,
            'concluded_posterior' => $concluded->posterior,
            'posterior' => $fresh->posterior,
        ];
    };

    $runA = $runSession(98765);
    $runB = $runSession(98765);

    // Determinism with the same seed: identical rounds and posterior across refits, undo, finish, and keepGoing.
    expect($runA['round0'])->toBe($runB['round0'])
        ->and($runA['round1'])->toBe($runB['round1'])
        ->and($runA['round0_refitted'])->toBe($runB['round0_refitted'])
        ->and($runA['concluded_posterior'])->toBe($runB['concluded_posterior'])
        ->and($runA['posterior'])->toBe($runB['posterior']);

    // Corrupt live posterior on session A, then run taste:session:replay and confirm exact equality!
    $livePosterior = $runA['posterior'];
    $sessionA = $runA['session'];
    $sessionA->update(['posterior' => ['corrupted' => true]]);

    $exitCode = Artisan::call('taste:session:replay', ['session' => $sessionA->id]);
    expect($exitCode)->toBe(0);

    $replayedSession = $sessionA->fresh();
    $assertPosteriorsMatch($livePosterior, $replayedSession->posterior);

    // EffectiveProfileService output stays consistent between live and replayed posteriors.
    $space = app(FeatureSpaceBuilder::class)->build($replayedSession->taxonomy_version);
    $settings = app(EngineSettingsFactory::class)->fromSession($replayedSession);
    $effective = app(EffectiveProfileService::class);

    $liveEffective = $effective->compute(PosteriorCodec::decode($livePosterior, $space, $settings), $space, $settings);
    $replayedEffective = $effective->compute(PosteriorCodec::decode($replayedSession->posterior, $space, $settings), $space, $settings);

    expect($replayedEffective->effectiveWeights)->toEqualWithDelta($liveEffective->effectiveWeights, 1e-12);
});

it('refits via MAP + Laplace at round end and conclusion including chip and comment weights and preserves undo/replay parity', function () {
    Event::fake([SessionConcluded::class]);

    Decisions::fake([
        '*' => Decisions::response([
            'group_style' => Decisions::choiceAnswer('praises', ['praises' => 0.90, 'criticizes' => 0.03, 'not_mentioned' => 0.07]),
            'group_layout' => Decisions::choiceAnswer('not_mentioned', ['praises' => 0.05, 'criticizes' => 0.05, 'not_mentioned' => 0.90]),
            'group_colour' => Decisions::choiceAnswer('not_mentioned', ['praises' => 0.05, 'criticizes' => 0.05, 'not_mentioned' => 0.90]),
            'group_type' => Decisions::choiceAnswer('not_mentioned', ['praises' => 0.05, 'criticizes' => 0.05, 'not_mentioned' => 0.90]),
            'group_imagery' => Decisions::choiceAnswer('not_mentioned', ['praises' => 0.05, 'criticizes' => 0.05, 'not_mentioned' => 0.90]),
            'group_shape' => Decisions::choiceAnswer('not_mentioned', ['praises' => 0.05, 'criticizes' => 0.05, 'not_mentioned' => 0.90]),
            'group_detail' => Decisions::choiceAnswer('not_mentioned', ['praises' => 0.05, 'criticizes' => 0.05, 'not_mentioned' => 0.90]),
            'group_mood' => Decisions::choiceAnswer('not_mentioned', ['praises' => 0.05, 'criticizes' => 0.05, 'not_mentioned' => 0.90]),
            'is_actionable_feedback' => Decisions::noulAnswer(0.95),
        ]),
    ]);

    config([
        'taste.evaluation.cold_start_size' => 3,
        'taste.evaluation.round_size' => 2,
        'taste.evaluation.min_swipes' => 3,
    ]);

    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();
    Design::factory()->count(6)->withCaptureAndAttributes()->create(['status' => DesignStatus::Published]);

    $sessionService = app(EvaluationSessionService::class);
    $evaluate = app(EvaluateService::class);
    $session = $sessionService->start($project, $user, SessionStartMode::Blank, null, $user, 54321);

    $c0 = $evaluate->next($session)['current']['design_id'];
    $evaluate->recordSwipe($session->fresh(), $c0, SwipeVerdict::Like, chips: ['Layout'], comment: 'Strong style');

    $c1 = $evaluate->next($session->fresh())['current']['design_id'];
    $res1 = $evaluate->recordSwipe($session->fresh(), $c1, SwipeVerdict::Dislike);
    $beforeRoundEnd = $res1['session']->posterior;

    // 3rd swipe completes Round 0 -> refit runs and diverges from pure online ADF.
    $c2 = $evaluate->next($session->fresh())['current']['design_id'];
    $res2 = $evaluate->recordSwipe($session->fresh(), $c2, SwipeVerdict::SuperLike);
    expect($res2['round_completed'])->toBeTrue();
    $liveRefitted = $res2['session']->posterior;

    // Build expected MAP + Laplace refit directly from package PreferenceModel::refit().
    $space = app(FeatureSpaceBuilder::class)->build($session->taxonomy_version);
    $settings = app(EngineSettingsFactory::class)->fromSession($session->fresh());
    $loader = app(DesignItemLoader::class);
    $model = new PreferenceModel($settings);
    $prior = Posterior::initial($space, $settings);

    $item0 = $loader->loadOne(Design::query()->findOrFail($c0), $space, $settings, $session->taxonomy_version);
    $item1 = $loader->loadOne(Design::query()->findOrFail($c1), $space, $settings, $session->taxonomy_version);
    $item2 = $loader->loadOne(Design::query()->findOrFail($c2), $space, $settings, $session->taxonomy_version);

    // Pure online ADF without refit for comparison.
    $adfOnly = $model->update($prior, $item0->features(), Verdict::Like);
    $adfOnly = $model->updateFocused($adfOnly, $item0->features(), $space, Verdict::Like, ['Layout'], $settings->chipWeight);
    $adfOnly = $model->updateFocused($adfOnly, $item0->features(), $space, Verdict::Like, ['Style'], $settings->commentSignalWeight);
    $adfOnly = $model->update($adfOnly, $item1->features(), Verdict::Dislike);
    $adfOnly = $model->update($adfOnly, $item2->features(), Verdict::SuperLike);

    $observations = [
        new SwipeObservation($item0->features(), Verdict::Like),
        new SwipeObservation($item0->features()->masked($space->focusMask(['Layout'])), Verdict::Like, $settings->chipWeight),
        new SwipeObservation($item0->features()->masked($space->focusMask(['Style'])), Verdict::Like, $settings->commentSignalWeight),
        new SwipeObservation($item1->features(), Verdict::Dislike),
        new SwipeObservation($item2->features(), Verdict::SuperLike),
    ];
    $expectedRefit = $model->refit($prior, $observations, $adfOnly);

    expect($liveRefitted['means'])->not->toBe($adfOnly->means);
    foreach ($expectedRefit->means as $i => $mean) {
        expect($liveRefitted['means'][$i])->toEqualWithDelta($mean, 1e-12);
        expect($liveRefitted['variances'][$i])->toEqualWithDelta($expectedRefit->variances[$i], 1e-12);
    }

    // Undo across round boundary restores exact pre-refit posterior; replay matches live pre-refit state!
    $undo = $evaluate->undoLast($res2['session']);
    expect($undo['session']->round)->toBe(0)
        ->and($undo['session']->posterior)->toBe($beforeRoundEnd);

    $replayedMidRound = $evaluate->replay($undo['session'], persist: false);
    foreach ($beforeRoundEnd['means'] as $i => $mean) {
        expect($replayedMidRound->means[$i])->toEqualWithDelta($mean, 1e-12);
        expect($replayedMidRound->variances[$i])->toEqualWithDelta($beforeRoundEnd['variances'][$i], 1e-12);
    }

    // Re-complete Round 0, then manually finish() in Round 1 after 1 more swipe -> conclusion refit + replay parity.
    $evaluate->recordSwipe($undo['session'], $c2, SwipeVerdict::SuperLike);
    $c3 = $evaluate->next($session->fresh())['current']['design_id'];
    $evaluate->recordSwipe($session->fresh(), $c3, SwipeVerdict::Dislike);
    $concluded = $evaluate->finish($session->fresh(), $user);

    $concludedLive = $concluded->posterior;
    $concluded->update(['posterior' => ['corrupted' => true]]);
    Artisan::call('taste:session:replay', ['session' => $concluded->id]);
    $concludedReplayed = $concluded->fresh()->posterior;

    foreach ($concludedLive['means'] as $i => $mean) {
        expect($concludedReplayed['means'][$i])->toEqualWithDelta($mean, 1e-12);
        expect($concludedReplayed['variances'][$i])->toEqualWithDelta($concludedLive['variances'][$i], 1e-12);
    }
});

it('keeps live and replay consistent when ParseSwipeCommentJob finishes after a round-end refit', function () {
    Event::fake([SessionConcluded::class]);
    Queue::fake([ParseSwipeCommentJob::class]);

    Decisions::fake([
        '*' => Decisions::response([
            'group_style' => Decisions::choiceAnswer('praises', ['praises' => 0.92, 'criticizes' => 0.03, 'not_mentioned' => 0.05]),
            'group_layout' => Decisions::choiceAnswer('not_mentioned', ['praises' => 0.05, 'criticizes' => 0.05, 'not_mentioned' => 0.90]),
            'group_colour' => Decisions::choiceAnswer('not_mentioned', ['praises' => 0.05, 'criticizes' => 0.05, 'not_mentioned' => 0.90]),
            'group_type' => Decisions::choiceAnswer('not_mentioned', ['praises' => 0.05, 'criticizes' => 0.05, 'not_mentioned' => 0.90]),
            'group_imagery' => Decisions::choiceAnswer('not_mentioned', ['praises' => 0.05, 'criticizes' => 0.05, 'not_mentioned' => 0.90]),
            'group_shape' => Decisions::choiceAnswer('not_mentioned', ['praises' => 0.05, 'criticizes' => 0.05, 'not_mentioned' => 0.90]),
            'group_detail' => Decisions::choiceAnswer('not_mentioned', ['praises' => 0.05, 'criticizes' => 0.05, 'not_mentioned' => 0.90]),
            'group_mood' => Decisions::choiceAnswer('not_mentioned', ['praises' => 0.05, 'criticizes' => 0.05, 'not_mentioned' => 0.90]),
            'is_actionable_feedback' => Decisions::noulAnswer(0.95),
        ]),
    ]);

    config([
        'taste.evaluation.cold_start_size' => 2,
        'taste.evaluation.round_size' => 2,
    ]);

    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();
    Design::factory()->count(5)->withCaptureAndAttributes()->create(['status' => DesignStatus::Published]);

    $session = app(EvaluationSessionService::class)->start($project, $user, SessionStartMode::Blank, null, $user, 13579);
    $evaluate = app(EvaluateService::class);

    // Swipe 0 has a comment, queued asynchronously; Swipe 1 completes Round 0 and triggers Round 0 refit before job runs.
    $c0 = $evaluate->next($session)['current']['design_id'];
    $res0 = $evaluate->recordSwipe($session->fresh(), $c0, SwipeVerdict::Like, comment: 'Love this style');

    $c1 = $evaluate->next($session->fresh())['current']['design_id'];
    $res1 = $evaluate->recordSwipe($session->fresh(), $c1, SwipeVerdict::Dislike);
    expect($res1['round_completed'])->toBeTrue()
        ->and($res1['session']->round)->toBe(1);

    // Late-arriving comment job runs in Round 1 -> rebuilds refitted posterior cleanly.
    app()->call([new ParseSwipeCommentJob($res0['swipe']->id, $project->id), 'handle']);

    $livePosterior = $session->fresh()->posterior;
    $replayed = $evaluate->replay($session->fresh(), persist: false);

    foreach ($livePosterior['means'] as $i => $mean) {
        expect($replayed->means[$i])->toEqualWithDelta($mean, 1e-12);
        expect($replayed->variances[$i])->toEqualWithDelta($livePosterior['variances'][$i], 1e-12);
    }
});
