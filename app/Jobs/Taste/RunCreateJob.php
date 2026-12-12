<?php

declare(strict_types=1);

namespace App\Jobs\Taste;

use App\Enums\Taste\GenerationStatus;
use App\Models\Taste\Generation;
use App\Models\Taste\Profile;
use App\Models\Taste\Project;
use App\Services\Taste\Create\CreateRunService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Throwable;

/**
 * Runs one Create generation end to end on the dedicated `create` queue
 * (its connection lease retry_after exceeds the 1800s timeout below).
 * The pending brief row is created before dispatch (see
 * ProjectCreateController) and passed here by id; execution is locked
 * per run so duplicate dispatches cannot execute the same run twice.
 */
final class RunCreateJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 1800;

    /**
     * @param  array{generate_images?: bool, directions_count?: int, reference_count?: int}  $options
     */
    public function __construct(
        public string $projectId,
        public ?string $profileId = null,
        public array $options = [],
        public ?string $generationId = null,
    ) {
        $this->onConnection((string) config('taste.create.queue_connection', 'create'));
        $this->onQueue((string) config('taste.create.queue', 'create'));
    }

    /**
     * @return list<WithoutOverlapping>
     */
    public function middleware(): array
    {
        $key = $this->generationId ?? ($this->projectId.'-'.($this->profileId ?? 'none'));

        return [
            new WithoutOverlapping('create-run-'.$key)
                ->expireAfter($this->timeout + 120)
                ->releaseAfter(10),
        ];
    }

    public function handle(CreateRunService $service): void
    {
        $project = Project::query()->findOrFail($this->projectId);
        $profile = $this->profileId !== null
            ? Profile::query()->findOrFail($this->profileId)
            : null;

        $briefGeneration = null;

        if ($this->generationId !== null) {
            $briefGeneration = Generation::query()->find($this->generationId);

            if ($briefGeneration === null) {
                return;
            }

            // A swept/terminal run must never execute (again): the
            // WithoutOverlapping lock drops true duplicates, and this
            // guards sequential redispatch after completion or sweep.
            if ($briefGeneration->status !== GenerationStatus::Pending) {
                return;
            }
        }

        $service->run($project, $profile, $this->options, $briefGeneration);
    }

    public function failed(Throwable $exception): void
    {
        if ($this->generationId === null) {
            return;
        }

        $briefGeneration = Generation::query()->find($this->generationId);

        if ($briefGeneration === null
            || $briefGeneration->status === GenerationStatus::Completed
            || $briefGeneration->status === GenerationStatus::Failed) {
            return;
        }

        if ($briefGeneration->idempotency_key !== null && $briefGeneration->idempotency_key !== '') {
            $briefGeneration->idempotency_key = 'released:'.$briefGeneration->id;
        }

        $briefGeneration->forceFill([
            'status' => GenerationStatus::Failed,
            'error' => 'failed: interrupted — '.$exception->getMessage(),
        ])->save();
    }
}
