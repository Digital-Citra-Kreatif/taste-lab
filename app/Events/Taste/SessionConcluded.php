<?php

declare(strict_types=1);

namespace App\Events\Taste;

use App\Models\Taste\EvaluationSession;
use App\Models\User;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

final class SessionConcluded
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public readonly EvaluationSession $session,
        public readonly ?User $actor = null,
    ) {}
}
