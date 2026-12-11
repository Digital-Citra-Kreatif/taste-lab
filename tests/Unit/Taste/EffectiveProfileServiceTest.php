<?php

declare(strict_types=1);

use App\Services\Taste\EffectiveProfileService;
use App\Services\Taste\Evaluation\PosteriorCodec;
use TasteLab\PreferenceEngine\Config\Settings;
use TasteLab\PreferenceEngine\Feature\AttributeDefinition;
use TasteLab\PreferenceEngine\Feature\FeatureSpace;
use TasteLab\PreferenceEngine\Model\Posterior;

function makeSampleSpace(): FeatureSpace
{
    return new FeatureSpace([
        AttributeDefinition::choice('visual_style', 'Style', ['minimal', 'editorial', 'brutalist'], core: true),
        AttributeDefinition::choice('type_primary', 'Type', ['serif', 'sans', 'mono'], core: true),
        AttributeDefinition::score('density', 'Layout', core: true),
        AttributeDefinition::tag('ornament_stat_boxes', 'Detail', core: false),
        AttributeDefinition::measured('m_palette_size', 'Measured', mean: 4.0, std: 1.5, core: false),
    ]);
}

it('applies like, dislike, neutral, and strength overrides onto a posterior with override variance', function (): void {
    $space = makeSampleSpace();
    $settings = Settings::defaults(); // overrideVariance = 0.05, overrideDefaultStrength = 1.0
    $base = Posterior::initial($space, $settings);

    // Give density an initial uncertain positive mean and editorial a mild negative mean.
    $means = $base->means;
    $variances = $base->variances;
    $means[$base->indexOf('density')] = 0.4;
    $variances[$base->indexOf('density')] = 0.8;
    $means[$base->indexOf('visual_style:editorial')] = -0.3;
    $variances[$base->indexOf('visual_style:editorial')] = 0.6;
    $means[$base->indexOf('ornament_stat_boxes')] = 0.9;
    $variances[$base->indexOf('ornament_stat_boxes')] = 0.3;
    $posterior = new Posterior($means, $variances, $base->featureNames, $base->featureSpaceHash);

    $service = new EffectiveProfileService;
    $result = $service->compute(
        posterior: $posterior,
        space: $space,
        settings: $settings,
        rawOverrides: [
            'visual_style:editorial' => [
                'feature' => 'visual_style:editorial',
                'direction' => 'like',
                'strength' => 1.6,
            ],
            'ornament_stat_boxes' => [
                'feature' => 'ornament_stat_boxes',
                'direction' => 'dislike',
                // default strength -> 1.0
            ],
            'density' => [
                'feature' => 'density',
                'direction' => 'neutral',
                'strength' => 1.5, // ignored for neutral -> mean 0.0
            ],
        ],
    );

    $eff = $result->effectivePosterior;

    expect($eff->meanOf('visual_style:editorial'))->toBe(1.6)
        ->and($eff->varianceOf('visual_style:editorial'))->toBe(0.05)
        ->and($eff->meanOf('ornament_stat_boxes'))->toBe(-1.0)
        ->and($eff->varianceOf('ornament_stat_boxes'))->toBe(0.05)
        ->and($eff->meanOf('density'))->toBe(0.0)
        ->and($eff->varianceOf('density'))->toBe(0.05)
        // Untouched features keep original posterior values.
        ->and($eff->meanOf('type_primary:serif'))->toBe(0.0)
        ->and($eff->varianceOf('type_primary:serif'))->toBe($settings->priorVariance);

    // Flat effective weights match effectivePosterior and round-trip through PosteriorCodec for inheritance.
    expect($result->effectiveWeights['visual_style:editorial'])->toBe(1.6)
        ->and($result->effectiveWeights['ornament_stat_boxes'])->toBe(-1.0)
        ->and($result->effectiveWeights['density'])->toBe(0.0);

    $inherited = PosteriorCodec::fromInheritedProfile(
        $result->effectiveWeights,
        $result->profileData->toArray(),
        $space,
        $settings,
    );

    expect($inherited)->not->toBeNull()
        ->and($inherited?->meanOf('visual_style:editorial'))->toBe(1.6)
        ->and($inherited?->varianceOf('visual_style:editorial'))->toBe($settings->inheritVarianceFloor)
        ->and($inherited?->meanOf('ornament_stat_boxes'))->toBe(-1.0)
        ->and($inherited?->meanOf('density'))->toBe(0.0);

    // Export reflects overrides cleanly.
    $likedKeys = array_map(fn ($t) => "{$t->attribute}:{$t->value}", $result->profileData->likes);
    $dislikedKeys = array_map(fn ($t) => "{$t->attribute}:{$t->value}", $result->profileData->dislikes);
    $neutralAttrs = array_map(fn ($n) => $n->attribute, $result->profileData->neutral);

    expect($likedKeys)->toContain('visual_style:editorial')
        ->and($dislikedKeys)->toContain('ornament_stat_boxes:no')
        ->and($neutralAttrs)->toContain('density');
});

it('ignores unknown override features gracefully and filters the reference pool with pins and exclusions', function (): void {
    $space = makeSampleSpace();
    $settings = Settings::defaults();
    $posterior = Posterior::initial($space, $settings);

    $service = new EffectiveProfileService;
    $result = $service->compute(
        posterior: $posterior,
        space: $space,
        settings: $settings,
        rawOverrides: [
            ['feature' => 'nonexistent_attr', 'direction' => 'like', 'strength' => 1.0],
            ['feature' => 'type_primary:serif', 'direction' => 'like', 'strength' => 1.2],
        ],
        likedDesignIds: ['d1', 'd2', 'd3', 'd4'],
        pinnedDesignIds: ['d3', 'd5'],
        excludedDesignIds: ['d2', 'd4'],
    );

    expect($result->appliedOverrides)->toHaveCount(1)
        ->and($result->effectiveWeights['type_primary:serif'])->toBe(1.2)
        // Pinned designs (d3, d5) are forced in first; d2 and d4 are excluded; d1 remains.
        ->and($result->referencePool)->toBe(['d3', 'd5', 'd1']);
});
