<?php

declare(strict_types=1);

namespace TasteLab\Ai\Embeddings;

/**
 * Embedding vector result with model identifier and vector dimensions.
 */
final readonly class EmbeddingResult
{
    /**
     * @param  list<float>  $vector
     */
    public function __construct(
        public array $vector,
        public string $model,
        public int $dims,
        public int $inputTokens = 0,
        public ?float $costUsd = null,
        public int $latencyMs = 0,
    ) {}

    /**
     * Pack into little-endian float32 BLOB for SQLite/MySQL storage (SPEC §6.6).
     */
    public function packFloat32(): string
    {
        return pack('g*', ...$this->vector);
    }

    /**
     * Unpack a little-endian float32 BLOB back into a float list.
     *
     * @return list<float>
     */
    public static function unpackFloat32(string $blob): array
    {
        if ($blob === '') {
            return [];
        }

        $unpacked = unpack('g*', $blob);

        return is_array($unpacked) ? array_values(array_map('floatval', $unpacked)) : [];
    }
}
