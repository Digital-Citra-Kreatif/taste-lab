<?php

declare(strict_types=1);

namespace TasteLab\Ai\Exceptions;

use RuntimeException;

/**
 * Thrown when structured model output fails JSON schema or custom validation.
 */
final class SchemaValidationException extends RuntimeException
{
    /**
     * @param  list<string>  $errors
     */
    public function __construct(
        public readonly array $errors,
        public readonly string $rawText = '',
        string $message = '',
    ) {
        parent::__construct(
            $message !== '' ? $message : 'Structured output validation failed: '.implode('; ', $errors)
        );
    }
}
