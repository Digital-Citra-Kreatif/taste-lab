<?php

declare(strict_types=1);

namespace App\Jobs\Taste;

use App\Models\Taste\Profile;
use App\Models\Taste\Project;
use App\Services\Taste\Create\CreateRunService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Runs one Create generation end to end on the queue (SPEC §10.2).
 * Progress is persisted on the brief generation row by CreateRunService.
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
    ) {}

    public function handle(CreateRunService $service): void
    {
        $project = Project::query()->findOrFail($this->projectId);
        $profile = $this->profileId !== null
            ? Profile::query()->findOrFail($this->profileId)
            : null;

        $service->run($project, $profile, $this->options);
    }
}
