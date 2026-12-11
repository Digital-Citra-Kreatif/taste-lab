<?php

declare(strict_types=1);

namespace TasteLab\Ai\Exceptions;

use RuntimeException;
use Throwable;

/**
 * Thrown when an embeddings request fails (SPEC §11.1: no request-time fallback).
 */
final class EmbeddingsException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?int $statusCode = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $statusCode ?? 0, $previous);
    }
}
