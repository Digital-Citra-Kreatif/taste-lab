<?php

declare(strict_types=1);

namespace TasteLab\Ai\Exceptions;

use RuntimeException;
use Throwable;

/**
 * Thrown when all models in a tier's failover chain fail (SPEC §11.3).
 */
final class TierCallFailedException extends RuntimeException
{
    /**
     * @param  list<array{provider: string, model: string, attempt: int, error: Throwable}>  $failures
     */
    public function __construct(
        public readonly string $tier,
        public readonly array $failures,
        string $message = '',
        ?Throwable $previous = null,
    ) {
        $last = $failures !== [] ? $failures[array_key_last($failures)]['error'] : $previous;

        parent::__construct(
            $message !== ''
                ? $message
                : sprintf(
                    'All models in tier [%s] failed after %d attempt(s): %s',
                    $tier,
                    count($failures),
                    $last?->getMessage() ?? 'Unknown error',
                ),
            0,
            $previous ?? $last,
        );
    }
}
