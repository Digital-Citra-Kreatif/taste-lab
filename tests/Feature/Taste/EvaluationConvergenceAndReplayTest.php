<?php

declare(strict_types=1);

use App\Enums\Taste\AttributeSource;
use App\Enums\Taste\DesignStatus;
use App\Enums\Taste\SessionStartMode;
use App\Enums\Taste\SessionStatus;
use App\Enums\Taste\SwipeVerdict;
use App\Events\Taste\SessionConcluded;
use App\Exceptions\Taste\InvalidLifecycleTransitionException;
use App\Models\Taste\Design;
use App\Models\Taste\DesignAttribute;
use App\Models\Taste\Project;
use App\Models\User;
use App\Services\Taste\EvaluateService;
use App\Services\Taste\EvaluationSessionService;
use Database\Seeders\TaxonomyV1Seeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use TasteLab\Decisions\Facades\Decisions;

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
    ]);

    $user = User::factory()->create();
    $designs = Design::factory()->count(12)->withCaptureAndAttributes()->create(['status' => DesignStatus::Published]);

    $sessionService = app(EvaluationSessionService::class);
    $evaluate = app(EvaluateService::class);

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
        $evaluate->undoLast($session->fresh()); // undo c3
        $evaluate->recordSwipe($session->fresh(), $c3, SwipeVerdict::Like, chips: ['Too plain']);

        $c4 = $evaluate->next($session->fresh())['current']['design_id'];
        $evaluate->recordSwipe($session->fresh(), $c4, SwipeVerdict::Dislike);

        $c5 = $evaluate->next($session->fresh())['current']['design_id'];
        $evaluate->recordSwipe($session->fresh(), $c5, SwipeVerdict::Like);

        $fresh = $session->fresh();

        return [
            'session' => $fresh,
            'round0' => $round0,
            'round1' => $fresh->round_queue,
            'posterior' => $fresh->posterior,
        ];
    };

    $runA = $runSession(98765);
    $runB = $runSession(98765);

    // Determinism with the same seed: identical rounds and posterior.
    expect($runA['round0'])->toBe($runB['round0'])
        ->and($runA['round1'])->toBe($runB['round1'])
        ->and($runA['posterior'])->toBe($runB['posterior']);

    // Corrupt live posterior on session A, then run taste:session:replay and confirm exact equality!
    $livePosterior = $runA['posterior'];
    $sessionA = $runA['session'];
    $sessionA->update(['posterior' => ['corrupted' => true]]);

    $exitCode = Artisan::call('taste:session:replay', ['session' => $sessionA->id]);
    expect($exitCode)->toBe(0);

    $replayed = $sessionA->fresh()->posterior;

    expect($replayed['feature_space_hash'])->toBe($livePosterior['feature_space_hash'])
        ->and($replayed['feature_names'])->toBe($livePosterior['feature_names']);

    foreach ($livePosterior['means'] as $i => $mean) {
        expect($replayed['means'][$i])->toEqualWithDelta($mean, 1e-12);
        expect($replayed['variances'][$i])->toEqualWithDelta($livePosterior['variances'][$i], 1e-12);
    }
});
