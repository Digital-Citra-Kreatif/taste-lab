<?php

declare(strict_types=1);

namespace App\Listeners\Taste;

use App\Events\Taste\SessionConcluded;
use App\Jobs\Taste\GenerateProfileJob;

/**
 * Queues profile generation whenever an evaluation session concludes (SPEC §8.8, §9.1).
 */
final class QueueProfileGeneration
{
    public function handle(SessionConcluded $event): void
    {
        GenerateProfileJob::dispatch(
            $event->session->id,
            $event->session->project_id,
        );
    }
}
