<?php

declare(strict_types=1);

namespace TasteLab\Curation\Exceptions;

use Throwable;

class FirecrawlException extends CurationException
{
    public function __construct(
        string $message,
        public readonly ?int $statusCode = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $statusCode ?? 0, $previous);
    }
}
