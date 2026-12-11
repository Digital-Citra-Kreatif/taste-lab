<?php

declare(strict_types=1);

use App\Models\Taste\EvaluationSession;
use App\Services\Taste\Evaluation\EngineSettingsFactory;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Storage;
use TasteLab\PreferenceEngine\Config\Settings;
use TasteLab\PreferenceEngine\Feature\AttributeDefinition;
use TasteLab\PreferenceEngine\Feature\FeatureSpace;
use TasteLab\PreferenceEngine\Selection\CoreInformationGainAcquisition;
use TasteLab\PreferenceEngine\Selection\MarginUncertaintyAcquisition;
use TasteLab\PreferenceEngine\Selection\PredictiveVarianceAcquisition;

it('defines taste configuration defaults from SPEC section 11.2 and defers evaluation defaults to Settings', function () {
    $factory = new EngineSettingsFactory;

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
        ->and($factory->fromArray(config('taste.evaluation'))->toArray())->toBe(Settings::defaults()->toArray())
        ->and(config('taste.evaluation.acquisition_strategy'))->toBe('core_information_gain');
});

it('configures sqlite WAL mode and the taste filesystem disk', function () {
    expect(config('database.connections.sqlite.journal_mode'))->toBe('wal')
        ->and(config('database.connections.sqlite.transaction_mode'))->toBe('IMMEDIATE')
        ->and(config('database.connections.sqlite.busy_timeout'))->toBe(5000)
        ->and(config('filesystems.disks.taste.driver'))->toBe('local')
        ->and(Storage::disk('taste'))->not->toBeNull();
});

it('maps every preference-engine setting, env override, acquisition policy, and chip rule from config(taste.evaluation)', function () {
    $factory = new EngineSettingsFactory;
    $mapped = $factory->fromSession();
    $defaults = Settings::defaults();

    expect($mapped->toArray())->toBe($defaults->toArray());

    // Env overrides must win over package Settings::defaults() when loading config/taste.php.
    $repo = Env::getRepository();
    $envKeys = [
        'TASTE_EVAL_PRIOR_VARIANCE' => '2.25',
        'TASTE_EVAL_NON_CORE_PRIOR_VARIANCE' => '0.42',
        'TASTE_EVAL_MEASURED_SCALE' => '0.33',
        'TASTE_EVAL_COLD_START_SIZE' => '16',
        'TASTE_EVAL_COLD_START_MIN_PER_STYLE' => '3',
        'TASTE_EVAL_LIKE_WEIGHT' => '1.75',
        'TASTE_EVAL_ACQUISITION_STRATEGY' => 'margin_uncertainty',
    ];
    $previous = [];
    foreach ($envKeys as $key => $value) {
        $previous[$key] = $repo->get($key);
        $repo->set($key, $value);
    }

    try {
        /** @var array<string, mixed> $reloaded */
        $reloaded = require config_path('taste.php');
        /** @var array<string, mixed> $evalConfig */
        $evalConfig = $reloaded['evaluation'];
        $envSettings = $factory->fromArray($evalConfig);

        expect($envSettings->priorVariance)->toBe(2.25)
            ->and($envSettings->nonCorePriorVariance)->toBe(0.42)
            ->and($envSettings->measuredScale)->toBe(0.33)
            ->and($envSettings->coldStartSize)->toBe(16)
            ->and($envSettings->coldStartMinPerOption)->toBe(3)
            ->and($envSettings->likeWeight)->toBe(1.75)
            ->and($evalConfig['acquisition_strategy'])->toBe('margin_uncertainty');

        // Explicit null env override for nullable float setting.
        $repo->set('TASTE_EVAL_NON_CORE_PRIOR_VARIANCE', 'null');
        /** @var array<string, mixed> $reloadedNull */
        $reloadedNull = require config_path('taste.php');
        /** @var array<string, mixed> $evalNullConfig */
        $evalNullConfig = $reloadedNull['evaluation'];
        expect($factory->fromArray($evalNullConfig)->nonCorePriorVariance)->toBeNull();
    } finally {
        foreach ($previous as $key => $oldValue) {
            if ($oldValue === null) {
                $repo->clear($key);
            } else {
                $repo->set($key, $oldValue);
            }
        }
    }

    $session = new EvaluationSession([
        'settings' => [
            'non_core_prior_variance' => 0.25,
            'cold_start_size' => 14,
            'acquisition_strategy' => 'predictive_variance',
            'min_swipes' => 25,
        ],
    ]);

    $overridden = $factory->fromSession($session);
    expect($overridden->nonCorePriorVariance)->toBe(0.25)
        ->and($overridden->coldStartSize)->toBe(14)
        ->and($overridden->minSwipes)->toBe(25);

    $space = new FeatureSpace([
        AttributeDefinition::score('density', 'Layout', core: true),
    ]);

    expect($factory->acquisitionStrategy($space))->toBeInstanceOf(CoreInformationGainAcquisition::class)
        ->and($factory->acquisitionStrategy($space, $session))->toBeInstanceOf(PredictiveVarianceAcquisition::class);

    config(['taste.evaluation.acquisition_strategy' => 'margin_uncertainty']);
    expect($factory->acquisitionStrategy($space))->toBeInstanceOf(MarginUncertaintyAcquisition::class);

    expect($factory->resolveChip('Layout'))->toBe(['targets' => ['Layout'], 'direction' => 'verdict'])
        ->and($factory->resolveChip('Too busy'))->toBe(['targets' => ['density', 'Detail'], 'direction' => 'negative'])
        ->and($factory->resolveChip('Too plain'))->toBe(['targets' => ['density', 'Detail'], 'direction' => 'positive'])
        ->and($factory->resolveChip('Feels dated'))->toBe(['targets' => [], 'direction' => 'none'])
        ->and($factory->resolveChip('Feels generic'))->toBe(['targets' => [], 'direction' => 'none']);
});
