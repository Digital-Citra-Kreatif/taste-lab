<?php

declare(strict_types=1);

use App\Services\Taste\Create\ReferenceSetException;
use App\Services\Taste\Create\TraitMapBuilder;

it('cites the best-scoring reference per trait within the 25% cap', function (): void {
    $traits = ['t1', 't2', 't3', 't4', 't5', 't6', 't7', 't8'];
    $refs = ['ref-a', 'ref-b', 'ref-c', 'ref-d'];

    $scores = [
        'ref-a' => ['t1' => 0.9, 't2' => 0.9, 't3' => 0.1, 't4' => 0.1, 't5' => 0.1, 't6' => 0.1, 't7' => 0.1, 't8' => 0.1],
        'ref-b' => ['t1' => 0.5, 't2' => 0.5, 't3' => 0.9, 't4' => 0.9, 't5' => 0.1, 't6' => 0.1, 't7' => 0.1, 't8' => 0.1],
        'ref-c' => ['t1' => 0.1, 't2' => 0.1, 't3' => 0.5, 't4' => 0.5, 't5' => 0.9, 't6' => 0.9, 't7' => 0.1, 't8' => 0.1],
        'ref-d' => ['t1' => 0.1, 't2' => 0.1, 't3' => 0.1, 't4' => 0.1, 't5' => 0.5, 't6' => 0.5, 't7' => 0.9, 't8' => 0.9],
    ];

    $built = app(TraitMapBuilder::class)->build($traits, $scores, $refs, 0.25);

    expect($built['violations'])->toBe([])
        ->and($built['trait_map'])->toHaveCount(8)
        ->and($built['citations'])->each(fn ($c) => $c->toBeLessThanOrEqual(2));

    app(TraitMapBuilder::class)->assertWithinCap($built['trait_map'], 8, 0.25);
});

it('assigns scarce traits before generalists fill their only reference cap (regression)', function (): void {
    // t8 is exhibited only by ref-d. Input-order greedy fills ref-d with
    // t6/t7 first and then cannot assign t8 within the cap; scarce-first
    // assignment finds the feasible map.
    $traits = ['t1', 't2', 't3', 't4', 't5', 't6', 't7', 't8'];
    $refs = ['ref-a', 'ref-b', 'ref-c', 'ref-d'];

    $scores = [
        'ref-a' => ['t1' => 0.9, 't2' => 0.9, 't3' => 0.1, 't4' => 0.1, 't5' => 0.1, 't6' => 0.8, 't7' => 0.8, 't8' => 0.0],
        'ref-b' => ['t1' => 0.8, 't2' => 0.8, 't3' => 0.9, 't4' => 0.9, 't5' => 0.1, 't6' => 0.1, 't7' => 0.1, 't8' => 0.0],
        'ref-c' => ['t1' => 0.1, 't2' => 0.1, 't3' => 0.8, 't4' => 0.8, 't5' => 0.9, 't6' => 0.1, 't7' => 0.1, 't8' => 0.0],
        'ref-d' => ['t1' => 0.1, 't2' => 0.1, 't3' => 0.1, 't4' => 0.1, 't5' => 0.8, 't6' => 0.9, 't7' => 0.9, 't8' => 0.9],
    ];

    $built = app(TraitMapBuilder::class)->build($traits, $scores, $refs, 0.25);

    expect($built['violations'])->toBe([])
        ->and($built['trait_map']['t8']['reference_id'] ?? null)->toBe('ref-d')
        ->and($built['citations'])->each(fn ($c) => $c->toBeLessThanOrEqual(2));

    app(TraitMapBuilder::class)->assertWithinCap($built['trait_map'], 8, 0.25);
});

it('fits traits within citation capacity by dropping the weakest (regression)', function (): void {
    // 7 traits at a 25% cap => 1 citation/reference; 6 references can only
    // cite 6 traits. The weakest liked trait must be dropped, not violated.
    $traits = ['t1', 't2', 't3', 't4', 't5', 't6', 't7'];
    $weights = ['t1' => 0.95, 't2' => 0.9, 't3' => 0.85, 't4' => 0.8, 't5' => 0.75, 't6' => 0.7, 't7' => 0.65];

    $fitted = TraitMapBuilder::fitWithinCapacity($traits, $weights, 6, 0.25);

    expect($fitted)->toHaveCount(6)
        ->and($fitted)->not->toContain('t7')
        ->and(count($fitted))->toBeLessThanOrEqual(TraitMapBuilder::maxCitations(count($fitted), 0.25) * 6);
});

it('flags traits no reference exhibits and cap breaches as violations', function (): void {
    $traits = ['t1', 't2', 't3', 't4'];
    $refs = ['ref-a', 'ref-b'];
    $scores = [
        'ref-a' => ['t1' => 0.9, 't2' => 0.9, 't3' => 0.9, 't4' => 0.0],
        'ref-b' => ['t1' => 0.1, 't2' => 0.1, 't3' => 0.1, 't4' => 0.0],
    ];

    $built = app(TraitMapBuilder::class)->build($traits, $scores, $refs, 0.25);

    expect($built['violations'])->not->toBeEmpty();
});

it('assertWithinCap throws when one reference supplies too many traits', function (): void {
    $map = [];

    for ($i = 1; $i <= 8; $i++) {
        $map['t'.$i] = ['reference_id' => $i <= 3 ? 'ref-a' : 'ref-b', 'score' => 0.9];
    }

    app(TraitMapBuilder::class)->assertWithinCap($map, 8, 0.25);
})->throws(ReferenceSetException::class, 'exceeding the 25% cap');
