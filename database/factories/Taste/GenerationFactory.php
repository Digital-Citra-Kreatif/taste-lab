<?php

declare(strict_types=1);

namespace Database\Factories\Taste;

use App\Enums\Taste\GenerationKind;
use App\Enums\Taste\GenerationStatus;
use App\Models\Taste\Generation;
use App\Models\Taste\Profile;
use App\Models\Taste\Project;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Generation>
 */
class GenerationFactory extends Factory
{
    protected $model = Generation::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $slug = Str::lower((string) Str::ulid());

        return [
            'project_id' => Project::factory(),
            'profile_id' => Profile::factory(),
            'kind' => GenerationKind::Direction,
            'parent_id' => null,
            'status' => GenerationStatus::Completed,
            'reference_ids' => [],
            'trait_map' => [
                'type_scale' => [],
                'color_temperature' => [],
            ],
            'output' => [
                'name' => 'Direction A — Quiet Editorial',
                'traits_emphasized' => ['type_primary:serif', 'whitespace', 'color_temperature'],
            ],
            'html_path' => "generations/{$slug}/direction.html",
            'screenshots' => [
                'fold' => "generations/{$slug}/fold.webp",
                'full' => "generations/{$slug}/full.webp",
                'mobile' => "generations/{$slug}/mobile.webp",
            ],
            'clone_check' => [
                'max_cosine' => 0.74,
                'is_near_copy' => 0.08,
                'layout_similarity' => 2,
                'passed' => true,
            ],
            'tier' => 'create',
            'model' => 'anthropic/claude-opus-5.5',
            'cost_usd' => 0.42,
            'error' => null,
        ];
    }

    public function brief(): static
    {
        return $this->state(fn (): array => [
            'kind' => GenerationKind::Brief,
            'html_path' => null,
            'screenshots' => null,
            'clone_check' => null,
            'output' => [
                'concept' => 'A warm editorial flagship grounded in crisp serif typography and generous vertical cadence.',
                'palette' => [
                    'canvas' => '#F7F3EC',
                    'ink' => '#1A1917',
                    'accent' => '#9A4B24',
                ],
                'bans' => ['no equal card grids', 'no stat boxes', 'no pill buttons'],
            ],
        ]);
    }

    public function image(): static
    {
        $slug = Str::lower((string) Str::ulid());

        return $this->state(fn (): array => [
            'kind' => GenerationKind::Image,
            'html_path' => null,
            'screenshots' => ['asset' => "generations/{$slug}/hero.webp"],
            'clone_check' => null,
            'tier' => 'image',
            'model' => 'google/gemini-nano-banana-3',
            'cost_usd' => 0.14,
        ]);
    }

    public function failed(string $error = 'Clone check exceeded cosine threshold 0.92'): static
    {
        return $this->state(fn (): array => [
            'status' => GenerationStatus::Failed,
            'error' => $error,
        ]);
    }
}
