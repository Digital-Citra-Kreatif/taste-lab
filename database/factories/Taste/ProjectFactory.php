<?php

declare(strict_types=1);

namespace Database\Factories\Taste;

use App\Enums\Taste\ProjectStatus;
use App\Models\Taste\Project;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Project>
 */
class ProjectFactory extends Factory
{
    protected $model = Project::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $brands = ['Kanso Studio', 'Veridian Labs', 'Atelier Sol', 'Northwind Coffee', 'Sable Architecture'];

        return [
            'name' => $this->faker->randomElement($brands).' Redesign',
            'client_name' => $this->faker->company(),
            'brief' => "## Goal\nLaunch a flagship marketing site with crisp editorial pacing.\n\n## Pages\n- Home\n- Work\n- About",
            'industry' => $this->faker->randomElement(['agency_studio', 'saas_devtools', 'architecture_real_estate', 'food_hospitality']),
            'owner_id' => User::factory(),
            'status' => ProjectStatus::Draft,
            'active_session_id' => null,
            'confirmed_profile_id' => null,
        ];
    }

    public function evaluating(): static
    {
        return $this->state(fn (): array => [
            'status' => ProjectStatus::Evaluating,
        ]);
    }

    public function profiled(): static
    {
        return $this->state(fn (): array => [
            'status' => ProjectStatus::Profiled,
        ]);
    }

    public function designing(): static
    {
        return $this->state(fn (): array => [
            'status' => ProjectStatus::Designing,
        ]);
    }

    public function done(): static
    {
        return $this->state(fn (): array => [
            'status' => ProjectStatus::Done,
        ]);
    }
}
