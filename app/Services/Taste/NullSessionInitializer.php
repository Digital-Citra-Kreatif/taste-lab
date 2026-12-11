<?php

declare(strict_types=1);

namespace App\Services\Taste;

use App\Models\Taste\EvaluationSession;
use App\Services\Taste\Contracts\SessionInitializer;

final class NullSessionInitializer implements SessionInitializer
{
    public function initialize(EvaluationSession $session, ?EvaluationSession $previousSession = null): void
    {
        // No-op until W9 connects the preference-engine package.
    }
}
