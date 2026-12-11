<?php

declare(strict_types=1);

namespace App\Support\Taste;

use InvalidArgumentException;

/**
 * Value object for little-endian float32 embedding vectors stored as BLOBs (SPEC §6.6).
 */
final readonly class EmbeddingVector
{
    /**
     * @param  list<float>  $values
     */
    private function __construct(
        public array $values,
    ) {}

    /**
     * @param  array<array-key, int|float>  $values
     */
    public static function fromArray(array $values): self
    {
        if ($values === []) {
            throw new InvalidArgumentException('Embedding vector cannot be empty.');
        }

        $normalized = [];

        foreach ($values as $value) {
            $float = (float) $value;

            if (! is_finite($float)) {
                throw new InvalidArgumentException('Embedding vector values must be finite numbers.');
            }

            $normalized[] = $float;
        }

        return new self($normalized);
    }

    public static function fromBinary(string $blob, ?int $expectedDims = null): self
    {
        $byteLength = strlen($blob);

        if ($byteLength === 0 || ($byteLength % 4) !== 0) {
            throw new InvalidArgumentException(sprintf(
                'Embedding binary length (%d bytes) must be a positive multiple of 4.',
                $byteLength,
            ));
        }

        /** @var array<int, float>|false $unpacked */
        $unpacked = unpack('g*', $blob);

        if ($unpacked === false) {
            throw new InvalidArgumentException('Failed to unpack float32 embedding binary.');
        }

        $values = array_values($unpacked);

        if ($expectedDims !== null && count($values) !== $expectedDims) {
            throw new InvalidArgumentException(sprintf(
                'Embedding dimension mismatch: expected %d, got %d.',
                $expectedDims,
                count($values),
            ));
        }

        return self::fromArray($values);
    }

    public function dims(): int
    {
        return count($this->values);
    }

    public function assertDims(int $expectedDims): void
    {
        if ($this->dims() !== $expectedDims) {
            throw new InvalidArgumentException(sprintf(
                'Embedding dimension mismatch: expected %d, got %d.',
                $expectedDims,
                $this->dims(),
            ));
        }
    }

    public function toBinary(): string
    {
        return pack('g*', ...$this->values);
    }

    /**
     * @return list<float>
     */
    public function toArray(): array
    {
        return $this->values;
    }

    public function norm(): float
    {
        $sumSquares = 0.0;

        foreach ($this->values as $value) {
            $sumSquares += $value * $value;
        }

        return sqrt($sumSquares);
    }

    public function normalized(): self
    {
        $norm = $this->norm();

        if ($norm === 0.0) {
            throw new InvalidArgumentException('Cannot normalize a zero-norm embedding vector.');
        }

        $scaled = array_map(
            static fn (float $value): float => $value / $norm,
            $this->values,
        );

        return new self($scaled);
    }

    public function dot(self $other): float
    {
        $this->assertSameDims($other);

        $sum = 0.0;

        foreach ($this->values as $index => $value) {
            $sum += $value * $other->values[$index];
        }

        return $sum;
    }

    public function cosine(self $other): float
    {
        $this->assertSameDims($other);

        $normA = $this->norm();
        $normB = $other->norm();

        if ($normA === 0.0 || $normB === 0.0) {
            return 0.0;
        }

        $similarity = $this->dot($other) / ($normA * $normB);

        return max(-1.0, min(1.0, $similarity));
    }

    private function assertSameDims(self $other): void
    {
        if ($this->dims() !== $other->dims()) {
            throw new InvalidArgumentException(sprintf(
                'Cannot compare embedding vectors with different dimensions (%d vs %d).',
                $this->dims(),
                $other->dims(),
            ));
        }
    }
}
