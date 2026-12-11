<?php

declare(strict_types=1);

namespace App\Services\Taste\Contracts;

use App\Models\Taste\EvaluationSession;

interface SessionInitializer
{
    /**
     * Initialize a newly started evaluation session (prior posterior, feature space hash, first round).
     *
     * W8 registers a no-op implementation leaving `posterior` null and `round_queue` empty;
     * W9 replaces it to populate the prior and round queue via `preference-engine`.
     */
    public function initialize(EvaluationSession $session, ?EvaluationSession $previousSession = null): void;
}
