<?php

declare(strict_types=1);

namespace App\Services\Taste\Create;

use App\Enums\Taste\GenerationKind;
use App\Enums\Taste\GenerationStatus;
use App\Models\Taste\Generation;
use App\Models\Taste\Profile;
use App\Models\Taste\Project;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use TasteLab\Ai\Models\AiCall;
use TasteLab\Ai\Tiers\TierClient;

/**
 * Optional generated imagery on the `image` tier (SPEC §10.2.5).
 * Off by default per run; callers check config/run flag first.
 */
final readonly class ImageGenerationService
{
    public function __construct(
        private TierClient $tiers,
    ) {}

    /**
     * @param  list<string>  $prompts
     * @return list<Generation>
     */
    public function generateForDirection(
        Project $project,
        Profile $profile,
        Generation $direction,
        array $prompts,
        ?Model $related = null,
    ): array {
        $generations = [];

        foreach ($prompts as $index => $prompt) {
            $response = $this->tiers->generateImage(
                task: 'create_image',
                prompt: $prompt,
                related: $related ?? $direction,
                projectId: $project->id,
                scope: AiCall::SCOPE_CREATE,
            );

            $image = $response->images?->first();

            if ($image === null) {
                continue;
            }

            $extension = match ($image->mime()) {
                'image/jpeg' => 'jpg',
                'image/webp' => 'webp',
                default => 'png',
            };
            $path = sprintf('generations/%s/images/image-%d.%s', $direction->id, $index + 1, $extension);
            Storage::disk((string) config('taste.storage.disk', 'taste'))->put($path, $image->content());

            $generation = new Generation([
                'project_id' => $project->id,
                'profile_id' => $profile->id,
                'kind' => GenerationKind::Image,
                'parent_id' => $direction->id,
                'status' => GenerationStatus::Completed,
                'output' => [
                    'prompt' => $prompt,
                    'path' => $path,
                    'mime' => $image->mime(),
                ],
                'tier' => $response->tier,
                'model' => $response->model,
                'cost_usd' => $response->costUsd,
            ]);
            $generation->save();

            $generations[] = $generation;
        }

        return $generations;
    }
}
