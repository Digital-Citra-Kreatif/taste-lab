<?php

declare(strict_types=1);

namespace App\Exceptions\Taste;

use DomainException;

final class ActiveSessionAlreadyExistsException extends DomainException
{
    public static function forProject(string $projectId): self
    {
        return new self(sprintf(
            'Project [%s] already has an active evaluation session.',
            $projectId,
        ));
    }
}
