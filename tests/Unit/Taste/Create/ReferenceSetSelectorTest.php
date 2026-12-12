<?php

declare(strict_types=1);

use App\Services\Taste\Create\ReferenceSetException;
use App\Services\Taste\Create\ReferenceSetSelector;

it('selects a greedy set cover of liked traits with pinned forced in', function (): void {
    $traits = [
        'density' => 0.9,
        'type_primary:serif' => 0.8,
        'mood_calm' => 0.7,
        'whitespace' => 0.6,
        'color_mode:light' => 0.5,
        'corners' => 0.4,
    ];

    $candidates = [
        'ref-a' => ['density' => 0.9, 'type_primary:serif' => 0.8],
        'ref-b' => ['mood_calm' => 0.9, 'whitespace' => 0.8],
        'ref-c' => ['color_mode:light' => 0.9, 'corners' => 0.8],
        'ref-d' => ['density' => 0.2],
        'ref-e' => ['mood_calm' => 0.2],
    ];

    $selected = app(ReferenceSetSelector::class)->select(
        traitWeights: $traits,
        candidateScores: $candidates,
        pinnedIds: ['ref-d'],
        targetCount: 6,
        minCount: 4,
        maxCount: 8,
    );

    expect($selected)->toContain('ref-d')
        ->and($selected)->toContain('ref-a')
        ->and($selected)->toContain('ref-b')
        ->and($selected)->toContain('ref-c')
        ->and(count($selected))->toBeLessThanOrEqual(6);
});

it('removes excluded references from the pool', function (): void {
    $traits = ['density' => 1.0, 'whitespace' => 1.0, 'corners' => 1.0, 'saturation' => 1.0];

    $candidates = [
        'ref-a' => ['density' => 1.0],
        'ref-b' => ['whitespace' => 1.0],
        'ref-c' => ['corners' => 1.0],
        'ref-d' => ['saturation' => 1.0],
        'ref-e' => ['density' => 1.0],
    ];

    $selected = app(ReferenceSetSelector::class)->select(
        traitWeights: $traits,
        candidateScores: $candidates,
        excludedIds: ['ref-e'],
        targetCount: 4,
        minCount: 4,
        maxCount: 8,
    );

    expect($selected)->not->toContain('ref-e');
});

it('pads to the target count when coverage saturates early (regression)', function (): void {
    // ref-a/ref-b/ref-c already cover every liked trait, so greedy cover
    // stops at 3 — below the 4-reference minimum. Selection must pad with
    // the best remaining references instead of throwing.
    $traits = ['density' => 0.9, 'whitespace' => 0.8, 'corners' => 0.7];

    $candidates = [
        'ref-a' => ['density' => 0.95, 'whitespace' => 0.9, 'corners' => 0.9],
        'ref-b' => ['density' => 0.9, 'whitespace' => 0.85, 'corners' => 0.85],
        'ref-c' => ['density' => 0.85, 'whitespace' => 0.8, 'corners' => 0.8],
        'ref-d' => ['density' => 0.4, 'whitespace' => 0.3, 'corners' => 0.2],
        'ref-e' => ['density' => 0.3, 'whitespace' => 0.2, 'corners' => 0.1],
        'ref-f' => ['density' => 0.2, 'whitespace' => 0.1, 'corners' => 0.05],
    ];

    $selected = app(ReferenceSetSelector::class)->select(
        traitWeights: $traits,
        candidateScores: $candidates,
        targetCount: 6,
        minCount: 4,
        maxCount: 8,
    );

    expect($selected)->toHaveCount(6)
        ->and($selected)->toContain('ref-a')
        ->and($selected)->toContain('ref-d');
});

it('throws when the pool has too few references', function (): void {
    app(ReferenceSetSelector::class)->select(
        traitWeights: ['density' => 1.0],
        candidateScores: ['ref-a' => ['density' => 1.0], 'ref-b' => ['density' => 1.0]],
        targetCount: 6,
        minCount: 4,
        maxCount: 8,
    );
})->throws(ReferenceSetException::class, 'at least 4 references');

it('throws when pinned references exceed the maximum count', function (): void {
    $pinned = ['ref-1', 'ref-2', 'ref-3', 'ref-4', 'ref-5', 'ref-6', 'ref-7', 'ref-8', 'ref-9'];
    $candidates = [];

    foreach ($pinned as $id) {
        $candidates[$id] = ['density' => 1.0];
    }

    app(ReferenceSetSelector::class)->select(
        traitWeights: ['density' => 1.0],
        candidateScores: $candidates,
        pinnedIds: $pinned,
        targetCount: 6,
        minCount: 4,
        maxCount: 8,
    );
})->throws(ReferenceSetException::class, 'exceed the maximum');

it('throws when there are no liked traits', function (): void {
    app(ReferenceSetSelector::class)->select(
        traitWeights: [],
        candidateScores: ['ref-a' => []],
    );
})->throws(ReferenceSetException::class);
