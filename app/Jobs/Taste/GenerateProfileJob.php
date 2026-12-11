<?php

declare(strict_types=1);

namespace App\Jobs\Taste;

use App\Enums\Taste\SessionStatus;
use App\Models\Taste\EvaluationSession;
use App\Services\Taste\Profile\ProfileWriterService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use TasteLab\Ai\Jobs\Middleware\EnforceAiBudget;
use TasteLab\Ai\Models\AiCall;

/**
 * Generates a new grounded Profile version after an evaluation session concludes (SPEC §8.8, §9.1).
 */
final class GenerateProfileJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(
        public readonly string $sessionId,
        public readonly ?string $projectId = null,
    ) {}

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [
            new EnforceAiBudget(AiCall::SCOPE_EVALUATION, $this->projectId),
        ];
    }

    public function handle(ProfileWriterService $writer): void
    {
        $session = EvaluationSession::query()
            ->with('project')
            ->find($this->sessionId);

        if ($session === null || $session->status !== SessionStatus::Concluded) {
            return;
        }

        $writer->generateForSession($session);
    }
}
