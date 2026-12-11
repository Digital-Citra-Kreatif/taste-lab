<?php

declare(strict_types=1);

use App\Enums\Taste\AttributeSource;
use App\Enums\Taste\DesignStatus;
use App\Enums\Taste\SessionStartMode;
use App\Enums\Taste\SwipeVerdict;
use App\Jobs\Taste\ParseSwipeCommentJob;
use App\Models\Taste\Design;
use App\Models\Taste\DesignAttribute;
use App\Models\Taste\Project;
use App\Models\Taste\Swipe;
use App\Models\User;
use App\Services\Taste\EvaluateService;
use App\Services\Taste\EvaluationSessionService;
use Database\Seeders\TaxonomyV1Seeder;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use TasteLab\Ai\Models\AiCall;
use TasteLab\Decisions\Facades\Decisions;
use TasteLab\Decisions\Requests\DecisionRequest;

beforeEach(function (): void {
    $this->seed(TaxonomyV1Seeder::class);
    Decisions::clearFake();
});

afterEach(function (): void {
    Decisions::clearFake();
});

it('dispatches ParseSwipeCommentJob only when a comment is provided and applies late-arriving actionable signals via DecisionsRunner', function () {
    Queue::fake();

    Storage::fake('taste');
    $im = imagecreatetruecolor(4, 4);
    ob_start();
    imagewebp($im, null, 80);
    $webpBytes = (string) ob_get_clean();
    imagedestroy($im);

    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();
    $designs = Design::factory()->count(4)->withCaptureAndAttributes()->create(['status' => DesignStatus::Published]);

    // Put a real WebP fold image on disk for designs[0] and known attributes for Type + Detail.
    $foldPath = $designs[0]->currentCapture->fold_path;
    Storage::disk('taste')->put($foldPath, $webpBytes);

    DesignAttribute::query()->updateOrCreate(
        ['design_id' => $designs[0]->id, 'attribute_key' => 'type_primary', 'taxonomy_version' => 1, 'source' => AttributeSource::Ai],
        ['capture_id' => $designs[0]->current_capture_id, 'distribution' => ['serif' => 1.0], 'value' => 'serif'],
    );
    DesignAttribute::query()->updateOrCreate(
        ['design_id' => $designs[0]->id, 'attribute_key' => 'ornament_gradients', 'taxonomy_version' => 1, 'source' => AttributeSource::Ai],
        ['capture_id' => $designs[0]->current_capture_id, 'distribution' => ['yes' => 0.95, 'no' => 0.05], 'value' => '0.95'],
    );

    $session = app(EvaluationSessionService::class)->start($project, $user, SessionStartMode::Blank, null, $user, 321);
    $evaluate = app(EvaluateService::class);

    // Swipe without comment -> no job dispatched.
    $evaluate->recordSwipe($session, $designs[1], SwipeVerdict::Like, comment: '   ');
    Queue::assertNotPushed(ParseSwipeCommentJob::class);

    // Swipe with comment -> job dispatched.
    $res = $evaluate->recordSwipe(
        $session->fresh(),
        $designs[0],
        SwipeVerdict::Like,
        comment: 'Love the serif typography, though the gradients feel distracting.',
    );
    /** @var Swipe $commentSwipe */
    $commentSwipe = $res['swipe'];
    Queue::assertPushed(ParseSwipeCommentJob::class, fn (ParseSwipeCommentJob $job): bool => $job->swipeId === $commentSwipe->id);

    // Simulate another swipe arriving BEFORE the queued comment job finishes (late-arriving update).
    $evaluate->recordSwipe($session->fresh(), $designs[2], SwipeVerdict::Dislike);
    $posteriorBeforeJob = $session->fresh()->posterior;

    Decisions::fake(function (DecisionRequest $request) {
        return Decisions::response([
            'group_style' => Decisions::choiceAnswer('not_mentioned', ['praises' => 0.05, 'criticizes' => 0.05, 'not_mentioned' => 0.90]),
            'group_layout' => Decisions::choiceAnswer('not_mentioned', ['praises' => 0.05, 'criticizes' => 0.05, 'not_mentioned' => 0.90]),
            'group_colour' => Decisions::choiceAnswer('not_mentioned', ['praises' => 0.05, 'criticizes' => 0.05, 'not_mentioned' => 0.90]),
            'group_type' => Decisions::choiceAnswer('praises', ['praises' => 0.91, 'criticizes' => 0.04, 'not_mentioned' => 0.05]),
            'group_imagery' => Decisions::choiceAnswer('not_mentioned', ['praises' => 0.05, 'criticizes' => 0.05, 'not_mentioned' => 0.90]),
            'group_shape' => Decisions::choiceAnswer('not_mentioned', ['praises' => 0.05, 'criticizes' => 0.05, 'not_mentioned' => 0.90]),
            'group_detail' => Decisions::choiceAnswer('criticizes', ['praises' => 0.03, 'criticizes' => 0.88, 'not_mentioned' => 0.09]),
            'group_mood' => Decisions::choiceAnswer('not_mentioned', ['praises' => 0.05, 'criticizes' => 0.05, 'not_mentioned' => 0.90]),
            'is_actionable_feedback' => Decisions::noulAnswer(0.94),
        ]);
    });

    app()->call([new ParseSwipeCommentJob($commentSwipe->id, $project->id), 'handle']);

    $commentSwipe->refresh();
    $updatedSession = $session->fresh();

    expect($commentSwipe->parsed_signals)->toBeArray()
        ->and($commentSwipe->parsed_signals['actionable'])->toBeTrue()
        ->and($commentSwipe->parsed_signals['groups']['Type']['applied_direction'])->toBe('like')
        ->and($commentSwipe->parsed_signals['groups']['Detail']['applied_direction'])->toBe('dislike')
        ->and($commentSwipe->parsed_signals['groups']['Style']['applied_direction'])->toBeNull();

    $serifIdx = array_search('type_primary:serif', $updatedSession->posterior['feature_names'], true);
    $gradIdx = array_search('ornament_gradients', $updatedSession->posterior['feature_names'], true);

    expect($updatedSession->posterior['means'][$serifIdx])->toBeGreaterThan($posteriorBeforeJob['means'][$serifIdx])
        ->and($updatedSession->posterior['means'][$gradIdx])->toBeLessThan($posteriorBeforeJob['means'][$gradIdx]);

    // Verify fold image was converted from WebP to PNG before sending to Decisions.
    Decisions::assertSent(function (DecisionRequest $request): bool {
        return $request->images !== []
            && str_starts_with($request->images[0]['image']->url, 'data:image/png;base64,');
    });
});

it('ignores non-actionable comments and undone swipes without changing posterior', function () {
    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();
    $designs = Design::factory()->count(2)->withCaptureAndAttributes()->create(['status' => DesignStatus::Published]);

    $session = app(EvaluationSessionService::class)->start($project, $user, SessionStartMode::Blank, null, $user, 654);
    $evaluate = app(EvaluateService::class);

    Decisions::fake([
        '*' => Decisions::response([
            'group_style' => Decisions::choiceAnswer('praises', ['praises' => 0.90, 'criticizes' => 0.05, 'not_mentioned' => 0.05]),
            'group_layout' => Decisions::choiceAnswer('not_mentioned', ['praises' => 0.05, 'criticizes' => 0.05, 'not_mentioned' => 0.90]),
            'group_colour' => Decisions::choiceAnswer('not_mentioned', ['praises' => 0.05, 'criticizes' => 0.05, 'not_mentioned' => 0.90]),
            'group_type' => Decisions::choiceAnswer('not_mentioned', ['praises' => 0.05, 'criticizes' => 0.05, 'not_mentioned' => 0.90]),
            'group_imagery' => Decisions::choiceAnswer('not_mentioned', ['praises' => 0.05, 'criticizes' => 0.05, 'not_mentioned' => 0.90]),
            'group_shape' => Decisions::choiceAnswer('not_mentioned', ['praises' => 0.05, 'criticizes' => 0.05, 'not_mentioned' => 0.90]),
            'group_detail' => Decisions::choiceAnswer('not_mentioned', ['praises' => 0.05, 'criticizes' => 0.05, 'not_mentioned' => 0.90]),
            'group_mood' => Decisions::choiceAnswer('not_mentioned', ['praises' => 0.05, 'criticizes' => 0.05, 'not_mentioned' => 0.90]),
            'is_actionable_feedback' => Decisions::noulAnswer(0.35),
        ]),
    ]);

    Queue::fake();
    $res = $evaluate->recordSwipe($session, $designs[0], SwipeVerdict::Like, comment: 'lol nice');
    $posteriorBefore = $session->fresh()->posterior;

    app()->call([new ParseSwipeCommentJob($res['swipe']->id, $project->id), 'handle']);

    $swipe = $res['swipe']->fresh();
    expect($swipe->parsed_signals['actionable'])->toBeFalse()
        ->and($session->fresh()->posterior)->toBe($posteriorBefore);

    // Also verify undone swipe is skipped by the job.
    $res2 = $evaluate->recordSwipe($session->fresh(), $designs[1], SwipeVerdict::Like, comment: 'Great layout');
    $evaluate->undoLast($session->fresh());

    app()->call([new ParseSwipeCommentJob($res2['swipe']->id, $project->id), 'handle']);
    expect($res2['swipe']->fresh()->parsed_signals)->toBeNull();
});

it('pauses comment job via EnforceAiBudget middleware when global daily budget is exceeded', function () {
    config(['taste.budgets.global_daily_usd' => 1.00]);

    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();
    $design = Design::factory()->withCaptureAndAttributes()->create(['status' => DesignStatus::Published]);

    AiCall::query()->create([
        'task' => 'comment_parse',
        'scope' => AiCall::SCOPE_EVALUATION,
        'tier' => 'decisions',
        'provider' => 'openrouter',
        'model' => 'typesafe/jev-1.14',
        'attempt' => 1,
        'success' => true,
        'cost_usd' => 1.25,
    ]);

    Queue::fake();
    $session = app(EvaluationSessionService::class)->start($project, $user, SessionStartMode::Blank, null, $user, 777);
    $res = app(EvaluateService::class)->recordSwipe($session, $design, SwipeVerdict::Like, comment: 'Crisp typography');

    $job = new class($res['swipe']->id, $project->id)
    {
        public ?int $releasedWith = null;

        public function __construct(
            public readonly string $swipeId,
            public readonly string $projectId,
        ) {}

        public function release(int $delay = 0): void
        {
            $this->releasedWith = $delay;
        }
    };

    $realJob = new ParseSwipeCommentJob($res['swipe']->id, $project->id);
    $middleware = $realJob->middleware()[0];

    $calledNext = false;
    $middleware->handle($job, function () use (&$calledNext): void {
        $calledNext = true;
    });

    expect($calledNext)->toBeFalse()
        ->and($job->releasedWith)->not->toBeNull();
});
