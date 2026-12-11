<?php

declare(strict_types=1);

namespace App\Console\Commands\Taste;

use App\Models\Taste\EvaluationSession;
use App\Services\Taste\EvaluateService;
use Illuminate\Console\Command;

final class ReplayEvaluationSessionCommand extends Command
{
    protected $signature = 'taste:session:replay {session : The evaluation session ID to replay}';

    protected $description = 'Rebuild an evaluation session posterior and convergence report from its recorded swipes.';

    public function handle(EvaluateService $evaluate): int
    {
        $sessionId = (string) $this->argument('session');
        $session = EvaluationSession::query()->find($sessionId);

        if ($session === null) {
            $this->error("Evaluation session [{$sessionId}] not found.");

            return self::FAILURE;
        }

        $posterior = $evaluate->replay($session, persist: true);
        $session->refresh();

        $convergence = is_array($session->convergence) ? $session->convergence : [];
        $meter = isset($convergence['meter']) && is_numeric($convergence['meter']) ? (float) $convergence['meter'] : 0.0;
        $totalSwipes = isset($convergence['total_swipes']) && is_numeric($convergence['total_swipes']) ? (int) $convergence['total_swipes'] : 0;

        $this->info(sprintf(
            'Replayed session [%s]: %d active swipes, %d features (hash %s), meter %.1f%%.',
            $session->id,
            $totalSwipes,
            $posterior->dimension(),
            substr($posterior->featureSpaceHash, 0, 12),
            $meter * 100.0,
        ));

        return self::SUCCESS;
    }
}
