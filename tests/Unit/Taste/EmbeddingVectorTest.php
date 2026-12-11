<?php

declare(strict_types=1);

use App\Support\Taste\EmbeddingVector;

it('packs and unpacks little-endian float32 vectors bit-for-bit including zero bytes', function () {
    $values = [0.0, 1.5, -2.25, 0.0, 0.125, -0.75];
    $vector = EmbeddingVector::fromArray($values);

    $blob = $vector->toBinary();

    expect(strlen($blob))->toBe(count($values) * 4)
        ->and($blob)->toBe(pack('g*', ...$values));

    $restored = EmbeddingVector::fromBinary($blob, count($values));

    expect($restored->dims())->toBe(count($values))
        ->and($restored->toArray())->toBe($values);
});

it('rejects empty, malformed, non-finite, or mismatched dimension vectors', function () {
    expect(fn () => EmbeddingVector::fromArray([]))
        ->toThrow(InvalidArgumentException::class);

    expect(fn () => EmbeddingVector::fromArray([1.0, NAN]))
        ->toThrow(InvalidArgumentException::class);

    expect(fn () => EmbeddingVector::fromArray([1.0, INF]))
        ->toThrow(InvalidArgumentException::class);

    expect(fn () => EmbeddingVector::fromBinary(''))
        ->toThrow(InvalidArgumentException::class);

    expect(fn () => EmbeddingVector::fromBinary('abc'))
        ->toThrow(InvalidArgumentException::class);

    $blob = EmbeddingVector::fromArray([1.0, 2.0, 3.0])->toBinary();

    expect(fn () => EmbeddingVector::fromBinary($blob, 4))
        ->toThrow(InvalidArgumentException::class);

    $a = EmbeddingVector::fromArray([1.0, 0.0]);
    $b = EmbeddingVector::fromArray([1.0, 0.0, 0.0]);

    expect(fn () => $a->cosine($b))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $a->dot($b))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $a->assertDims(3))->toThrow(InvalidArgumentException::class);
});

it('computes norm, normalization, dot product, and cosine similarity accurately', function () {
    $a = EmbeddingVector::fromArray([3.0, 4.0]);
    $b = EmbeddingVector::fromArray([-4.0, 3.0]);
    $c = EmbeddingVector::fromArray([-3.0, -4.0]);
    $zero = EmbeddingVector::fromArray([0.0, 0.0]);

    expect($a->norm())->toBe(5.0)
        ->and($a->normalized()->toArray())->toEqualWithDelta([0.6, 0.8], 1e-6)
        ->and($a->dot($b))->toBe(0.0)
        ->and($a->cosine($a))->toEqualWithDelta(1.0, 1e-6)
        ->and($a->cosine($b))->toEqualWithDelta(0.0, 1e-6)
        ->and($a->cosine($c))->toEqualWithDelta(-1.0, 1e-6)
        ->and($a->cosine($zero))->toBe(0.0);

    expect(fn () => $zero->normalized())->toThrow(InvalidArgumentException::class);
});
