<?php

declare(strict_types=1);

use App\Models\Taste\EvaluationSession;
use App\Services\Taste\Evaluation\EngineSettingsFactory;
use Illuminate\Support\Facades\Storage;
use TasteLab\PreferenceEngine\Config\Settings;
use TasteLab\PreferenceEngine\Feature\AttributeDefinition;
use TasteLab\PreferenceEngine\Feature\FeatureSpace;
use TasteLab\PreferenceEngine\Selection\CoreInformationGainAcquisition;
use TasteLab\PreferenceEngine\Selection\MarginUncertaintyAcquisition;
use TasteLab\PreferenceEngine\Selection\PredictiveVarianceAcquisition;

it('defines taste configuration defaults from SPEC sections 8 and 11.2', function () {
    expect(config('taste.providers.openrouter.url'))->toBe('https://openrouter.ai/api/v1')
        ->and(config('taste.providers.meta.url'))->toBe('https://api.meta.ai/v1')
        ->and(config('taste.tiers.cheap.provider'))->toBe('meta')
        ->and(config('taste.tiers.cheap.model'))->toBe('muse-ember-1.1')
        ->and(config('taste.tiers.profile.model'))->toBe('anthropic/claude-sonnet-5.5')
        ->and(config('taste.tiers.create.model'))->toBe('anthropic/claude-opus-5.5')
        ->and(config('taste.tiers.image.model'))->toBe('google/gemini-nano-banana-3')
        ->and(config('taste.decisions.model'))->toBe('typesafe/jev-1.14')
        ->and(config('taste.decisions.fallbacks'))->toBe(['openai/gpt-6-luna-decisions'])
        ->and(config('taste.decisions.timeout_seconds'))->toBe(20)
        ->and(config('taste.embeddings.model'))->toBe('google/gemini-embedding-2')
        ->and(config('taste.budgets.curation_monthly_usd'))->toBe(50.0)
        ->and(config('taste.budgets.project_create_usd'))->toBe(10.0)
        ->and(config('taste.budgets.global_daily_usd'))->toBe(20.0)
        ->and(config('taste.evaluation.prior_variance'))->toBe(1.0)
        ->and(config('taste.evaluation.inherit_variance'))->toBe(0.5)
        ->and(config('taste.evaluation.round_size'))->toBe(10)
        ->and(config('taste.evaluation.cold_start_size'))->toBe(24)
        ->and(config('taste.evaluation.min_swipes'))->toBe(30)
        ->and(config('taste.evaluation.max_swipes'))->toBe(80)
        ->and(config('taste.evaluation.settled_confidence'))->toBe(0.85)
        ->and(config('taste.evaluation.settled_share'))->toBe(0.80)
        ->and(config('taste.evaluation.min_accuracy'))->toBe(0.75);
});

it('configures sqlite WAL mode and the taste filesystem disk', function () {
    expect(config('database.connections.sqlite.journal_mode'))->toBe('wal')
        ->and(config('database.connections.sqlite.transaction_mode'))->toBe('IMMEDIATE')
        ->and(config('database.connections.sqlite.busy_timeout'))->toBe(5000)
        ->and(config('filesystems.disks.taste.driver'))->toBe('local')
        ->and(Storage::disk('taste'))->not->toBeNull();
});

it('maps every preference-engine setting and chip rule from config(taste.evaluation)', function () {
    $factory = new EngineSettingsFactory;
    $mapped = $factory->fromSession();
    $defaults = Settings::defaults();

    expect($mapped->toArray())->toBe($defaults->toArray());

    $session = new EvaluationSession([
        'settings' => [
            'non_core_prior_variance' => 0.15,
            'cold_start_size' => 12,
            'acquisition_strategy' => 'core_information_gain',
            'min_swipes' => 25,
        ],
    ]);

    $overridden = $factory->fromSession($session);
    expect($overridden->nonCorePriorVariance)->toBe(0.15)
        ->and($overridden->coldStartSize)->toBe(12)
        ->and($overridden->minSwipes)->toBe(25);

    $space = new FeatureSpace([
        AttributeDefinition::score('density', 'Layout', core: true),
    ]);

    expect($factory->acquisitionStrategy($space, $session))->toBeInstanceOf(CoreInformationGainAcquisition::class)
        ->and($factory->acquisitionStrategy($space))->toBeInstanceOf(PredictiveVarianceAcquisition::class);

    config(['taste.evaluation.acquisition_strategy' => 'margin_uncertainty']);
    expect($factory->acquisitionStrategy($space))->toBeInstanceOf(MarginUncertaintyAcquisition::class);

    expect($factory->resolveChip('Layout'))->toBe(['targets' => ['Layout'], 'direction' => 'verdict'])
        ->and($factory->resolveChip('Too busy'))->toBe(['targets' => ['density', 'Detail'], 'direction' => 'negative'])
        ->and($factory->resolveChip('Too plain'))->toBe(['targets' => ['density', 'Detail'], 'direction' => 'positive'])
        ->and($factory->resolveChip('Feels dated'))->toBe(['targets' => [], 'direction' => 'none'])
        ->and($factory->resolveChip('Feels generic'))->toBe(['targets' => [], 'direction' => 'none']);
});
