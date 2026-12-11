<?php

declare(strict_types=1);

use App\Models\Taste\Profile;
use App\Services\Taste\Profile\ProfileDiffService;

it('computes trait, moodboard, narrative, notes, and weight diffs between candidate and confirmed baseline', function (): void {
    $baseline = new Profile([
        'version' => 1,
        'export' => [
            'likes' => [
                ['attribute' => 'type_primary', 'value' => 'serif', 'strength' => 0.75],
                ['attribute' => 'visual_style', 'value' => 'editorial', 'strength' => 0.80],
            ],
            'dislikes' => [
                ['attribute' => 'ornament_stat_boxes', 'value' => 'yes', 'strength' => 0.70],
            ],
            'neutral' => [
                ['attribute' => 'corners'],
            ],
            'unclear' => [
                ['attribute' => 'density'],
            ],
        ],
        'effective_weights' => [
            'type_primary:serif' => 1.5,
            'visual_style:editorial' => 1.6,
            'corners' => 0.0,
        ],
        'pinned_design_ids' => ['d1'],
        'excluded_design_ids' => [],
        'narrative_md' => "Line one.\nLine two.",
        'notes' => 'Initial notes.',
    ]);
    $baseline->id = 'prof-1';

    $candidate = new Profile([
        'version' => 2,
        'export' => [
            'likes' => [
                ['attribute' => 'type_primary', 'value' => 'serif', 'strength' => 0.90], // strength changed
                ['attribute' => 'density', 'value' => 'low', 'strength' => 0.50], // moved unclear -> like
            ],
            'dislikes' => [
                ['attribute' => 'ornament_stat_boxes', 'value' => 'yes', 'strength' => 0.70],
                ['attribute' => 'visual_style', 'value' => 'editorial', 'strength' => 0.60], // moved like -> dislike
            ],
            'neutral' => [
                ['attribute' => 'corners'],
            ],
            'unclear' => [],
        ],
        'effective_weights' => [
            'type_primary:serif' => 1.8,
            'visual_style:editorial' => -1.2,
            'density' => -1.0,
        ],
        'pinned_design_ids' => ['d1', 'd2'],
        'excluded_design_ids' => ['d3'],
        'narrative_md' => "Line one.\nUpdated line two.\nLine three.",
        'notes' => 'Updated notes.',
    ]);
    $candidate->id = 'prof-2';

    $diff = (new ProfileDiffService)->diff(
        baseline: $baseline,
        candidate: $candidate,
        attributeLabels: [
            'type_primary' => 'Primary typeface',
            'visual_style' => 'Visual style',
            'density' => 'Visual density',
        ],
        designLabels: [
            'd2' => 'Studio Two',
            'd3' => 'Outlier Three',
        ],
    );

    expect($diff['has_changes'])->toBeTrue()
        ->and($diff['baseline_version'])->toBe(1)
        ->and($diff['candidate_version'])->toBe(2);

    $traitsByKey = [];
    foreach ($diff['traits'] as $trait) {
        $traitsByKey[$trait['key']] = $trait;
    }

    expect($traitsByKey['type_primary:serif']['kind'])->toBe('strength_changed')
        ->and($traitsByKey['visual_style:editorial']['kind'])->toBe('moved')
        ->and($traitsByKey['visual_style:editorial']['before_column'])->toBe('like')
        ->and($traitsByKey['visual_style:editorial']['after_column'])->toBe('dislike')
        ->and($traitsByKey['density']['kind'])->toBe('moved')
        ->and($traitsByKey['density']['before_column'])->toBe('unclear')
        ->and($traitsByKey['density']['after_column'])->toBe('like');

    expect($diff['moodboard']['pinned_added'])->toBe([['id' => 'd2', 'label' => 'Studio Two']])
        ->and($diff['moodboard']['excluded_added'])->toBe([['id' => 'd3', 'label' => 'Outlier Three']])
        ->and($diff['narrative']['changed'])->toBeTrue()
        ->and($diff['notes']['changed'])->toBeTrue()
        ->and($diff['weight_deltas'][0]['feature'])->toBe('visual_style:editorial');
});
