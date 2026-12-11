<?php

declare(strict_types=1);

use App\Enums\Taste\AttributeKind;
use App\Enums\Taste\AttributeSource;
use App\Enums\Taste\CrawlRunStatus;
use App\Enums\Taste\DesignStatus;
use App\Enums\Taste\EmbeddingKind;
use App\Enums\Taste\GenerationKind;
use App\Enums\Taste\GenerationStatus;
use App\Enums\Taste\ProfileStatus;
use App\Enums\Taste\ProjectStatus;
use App\Enums\Taste\SessionStartMode;
use App\Enums\Taste\SessionStatus;
use App\Enums\Taste\SourceKind;
use App\Enums\Taste\SwipeVerdict;
use App\Exceptions\Taste\ActiveSessionAlreadyExistsException;
use App\Models\Taste\CrawlRun;
use App\Models\Taste\Design;
use App\Models\Taste\DesignAttribute;
use App\Models\Taste\DesignCapture;
use App\Models\Taste\DesignEmbedding;
use App\Models\Taste\EvaluationSession;
use App\Models\Taste\Generation;
use App\Models\Taste\Profile;
use App\Models\Taste\Project;
use App\Models\Taste\Setting;
use App\Models\Taste\Source;
use App\Models\Taste\Swipe;
use App\Models\Taste\TaxonomyAttribute;
use App\Models\User;
use App\Support\Taste\EmbeddingVector;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

it('casts enums, JSON fields, soft deletes, and relations across taste models', function () {
    $owner = User::factory()->create();
    $source = Source::factory()->create(['kind' => SourceKind::Gallery]);
    $crawlRun = CrawlRun::factory()->for($source)->create();

    $design = Design::factory()->for($source)->create([
        'url' => Design::normalizeUrl('HTTPS://Example.COM:443/work/'),
        'status' => DesignStatus::Published,
    ]);
    $capture = DesignCapture::factory()->for($design)->create();
    $design->update(['current_capture_id' => $capture->id]);

    $attribute = DesignAttribute::factory()->for($design)->for($capture, 'capture')->create();

    $project = Project::factory()->for($owner, 'owner')->create([
        'status' => ProjectStatus::Evaluating,
    ]);

    $session = EvaluationSession::factory()->create([
        'project_id' => $project->id,
        'swiper_type' => User::class,
        'swiper_id' => $owner->id,
        'status' => SessionStatus::Running,
        'start_mode' => SessionStartMode::Blank,
    ]);
    $project->update(['active_session_id' => $session->id]);

    $profile = Profile::factory()->create([
        'project_id' => $project->id,
        'session_id' => $session->id,
        'status' => ProfileStatus::Confirmed,
        'confirmed_by' => $owner->id,
        'confirmed_at' => now(),
    ]);
    $project->update(['confirmed_profile_id' => $profile->id]);

    $brief = Generation::factory()->brief()->create([
        'project_id' => $project->id,
        'profile_id' => $profile->id,
    ]);
    $direction = Generation::factory()->create([
        'project_id' => $project->id,
        'profile_id' => $profile->id,
        'parent_id' => $brief->id,
    ]);

    $posteriorBefore = [
        'mean' => ['bias' => 0.25, 'visual_style:editorial' => 0.91],
        'variance' => ['bias' => 0.72, 'visual_style:editorial' => 0.34],
    ];

    $swipe = Swipe::factory()->create([
        'session_id' => $session->id,
        'design_id' => $design->id,
        'verdict' => SwipeVerdict::SuperLike,
        'posterior_before' => $posteriorBefore,
    ]);

    expect($design->url)->toBe('https://example.com/work')
        ->and(Str::isUlid($design->id))->toBeTrue()
        ->and($source->kind)->toBe(SourceKind::Gallery)
        ->and($crawlRun->status)->toBe(CrawlRunStatus::Completed)
        ->and($crawlRun->source->is($source))->toBeTrue()
        ->and($design->currentCapture?->is($capture))->toBeTrue()
        ->and($design->attributes)->toHaveCount(1)
        ->and($attribute->source)->toBe(AttributeSource::Ai)
        ->and($project->status)->toBe(ProjectStatus::Evaluating)
        ->and($project->owner?->is($owner))->toBeTrue()
        ->and($project->activeSession?->is($session))->toBeTrue()
        ->and($project->confirmedProfile?->is($profile))->toBeTrue()
        ->and($session->swiper?->is($owner))->toBeTrue()
        ->and($session->status)->toBe(SessionStatus::Running)
        ->and($session->start_mode)->toBe(SessionStartMode::Blank)
        ->and($profile->status)->toBe(ProfileStatus::Confirmed)
        ->and($profile->confirmedByUser?->is($owner))->toBeTrue()
        ->and($brief->kind)->toBe(GenerationKind::Brief)
        ->and($direction->status)->toBe(GenerationStatus::Completed)
        ->and($direction->parent?->is($brief))->toBeTrue()
        ->and($brief->children)->toHaveCount(1)
        ->and($swipe->verdict)->toBe(SwipeVerdict::SuperLike)
        ->and($swipe->posterior_before)->toBe($posteriorBefore);

    // Verify posterior_before is stored gzip-compressed in the raw DB column.
    $rawPosterior = DB::table('taste_swipes')->where('id', $swipe->id)->value('posterior_before');
    expect(is_string($rawPosterior))->toBeTrue()
        ->and(str_starts_with($rawPosterior, "\x1f\x8b"))->toBeTrue();

    // Verify soft deletes on Design and Project.
    $design->delete();
    $project->delete();
    expect(Design::query()->find($design->id))->toBeNull()
        ->and(Design::withTrashed()->find($design->id))->not->toBeNull()
        ->and(Project::query()->find($project->id))->toBeNull()
        ->and(Project::withTrashed()->find($project->id))->not->toBeNull();
});

it('persists packed float32 embeddings and refuses cross-model similarity', function () {
    $designA = Design::factory()->create();
    $designB = Design::factory()->create();

    $vecA = EmbeddingVector::fromArray([0.0, 1.0, 0.0, 0.0]);
    $vecB = EmbeddingVector::fromArray([0.0, 0.8, 0.6, 0.0]);

    $embA = (new DesignEmbedding([
        'design_id' => $designA->id,
        'kind' => EmbeddingKind::Image,
        'model' => 'google/gemini-embedding-2',
    ]))->fillFromVector($vecA);
    $embA->save();

    $embB = (new DesignEmbedding([
        'design_id' => $designB->id,
        'kind' => EmbeddingKind::Image,
        'model' => 'google/gemini-embedding-2',
    ]))->fillFromVector($vecB);
    $embB->save();

    $reloadedA = DesignEmbedding::query()->findOrFail($embA->id);
    $reloadedB = DesignEmbedding::query()->findOrFail($embB->id);

    expect($reloadedA->toVector()->toArray())->toEqualWithDelta([0.0, 1.0, 0.0, 0.0], 1e-6)
        ->and($reloadedA->cosineSimilarityWith($reloadedB))->toEqualWithDelta(0.8, 1e-6);

    $otherModel = (new DesignEmbedding([
        'design_id' => $designB->id,
        'kind' => EmbeddingKind::Image,
        'model' => 'cohere/embed-5-fast',
    ]))->fillFromVector($vecB);
    $otherModel->save();

    expect(fn () => $reloadedA->cosineSimilarityWith($otherModel))
        ->toThrow(InvalidArgumentException::class);
});

it('enforces at most one active session per project at both model and DB levels', function () {
    $project = Project::factory()->create();

    $active = EvaluationSession::factory()->create([
        'project_id' => $project->id,
        'status' => SessionStatus::Running,
    ]);

    // Model-level guard blocks a second running session.
    expect(fn () => EvaluationSession::factory()->create([
        'project_id' => $project->id,
        'status' => SessionStatus::Running,
    ]))->toThrow(ActiveSessionAlreadyExistsException::class);

    // Model-level guard also blocks a concluded session while one is running.
    expect(fn () => EvaluationSession::factory()->concluded()->create([
        'project_id' => $project->id,
    ]))->toThrow(ActiveSessionAlreadyExistsException::class);

    // Multiple archived sessions are allowed on the same project.
    $archivedOne = EvaluationSession::factory()->archived()->create([
        'project_id' => $project->id,
    ]);
    $archivedTwo = EvaluationSession::factory()->archived()->create([
        'project_id' => $project->id,
    ]);

    // Model-level guard blocks un-archiving while another active session exists.
    expect(function () use ($archivedOne): void {
        $archivedOne->status = SessionStatus::Running;
        $archivedOne->save();
    })->toThrow(ActiveSessionAlreadyExistsException::class);

    // DB-level partial unique index blocks raw inserts bypassing Eloquent.
    expect(fn () => DB::table('taste_evaluation_sessions')->insert([
        'id' => (string) Str::ulid(),
        'project_id' => $project->id,
        'status' => SessionStatus::Concluded->value,
        'start_mode' => SessionStartMode::Blank->value,
        'taxonomy_version' => 1,
        'round' => 0,
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);

    // Archiving the current active session allows a new active session.
    $active->update([
        'status' => SessionStatus::Archived,
        'archived_at' => now(),
        'archived_reason' => 'Reset',
    ]);

    $replacement = EvaluationSession::factory()->create([
        'project_id' => $project->id,
        'status' => SessionStatus::Running,
    ]);

    expect(EvaluationSession::query()->where('project_id', $project->id)->active()->count())->toBe(1)
        ->and(EvaluationSession::query()->where('project_id', $project->id)->archived()->count())->toBe(3)
        ->and($replacement->id)->not->toBe($archivedTwo->id);
});

it('enforces active swipe uniqueness per session and design while allowing undone and generation swipes', function () {
    $session = EvaluationSession::factory()->create();
    $design = Design::factory()->create();

    $first = Swipe::factory()->create([
        'session_id' => $session->id,
        'design_id' => $design->id,
        'verdict' => SwipeVerdict::Like,
    ]);

    expect(fn () => Swipe::factory()->create([
        'session_id' => $session->id,
        'design_id' => $design->id,
        'verdict' => SwipeVerdict::Dislike,
    ]))->toThrow(QueryException::class);

    $first->update(['undone_at' => now()]);

    $replacement = Swipe::factory()->create([
        'session_id' => $session->id,
        'design_id' => $design->id,
        'verdict' => SwipeVerdict::Dislike,
    ]);

    $genA = Generation::factory()->create(['project_id' => $session->project_id]);
    $genB = Generation::factory()->create(['project_id' => $session->project_id]);
    Swipe::factory()->forGeneration($genA)->create(['session_id' => $session->id]);
    Swipe::factory()->forGeneration($genB)->create(['session_id' => $session->id]);

    expect(Swipe::query()->where('session_id', $session->id)->notUndone()->count())->toBe(3)
        ->and(Swipe::query()->where('session_id', $session->id)->undone()->count())->toBe(1)
        ->and($replacement->verdict)->toBe(SwipeVerdict::Dislike);
});

it('supports query scopes on designs, taxonomy attributes, and key-value settings', function () {
    Design::factory()->create(['status' => DesignStatus::Published, 'industry' => 'saas_devtools']);
    Design::factory()->inReview()->create(['industry' => 'agency_studio']);
    Design::factory()->rejected()->create(['industry' => 'fintech_finance']);

    TaxonomyAttribute::factory()->choice()->create([
        'key' => 'custom_v2_attr',
        'version' => 2,
        'core' => true,
        'in_preference_model' => true,
        'kind' => AttributeKind::Choice,
    ]);

    Setting::setValue('budgets.global_daily_usd', 25.5);

    expect(Design::query()->published()->count())->toBe(1)
        ->and(Design::query()->inReview()->count())->toBe(1)
        ->and(Design::query()->industry('saas_devtools')->count())->toBe(1)
        ->and(TaxonomyAttribute::query()->forVersion(2)->core()->inPreferenceModel()->count())->toBe(1)
        ->and(Setting::getValue('budgets.global_daily_usd'))->toBe(25.5)
        ->and(Setting::getValue('missing.key', 'fallback'))->toBe('fallback');
});
