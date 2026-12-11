<?php

declare(strict_types=1);

namespace Database\Factories\Taste;

use App\Enums\Taste\SessionStartMode;
use App\Enums\Taste\SessionStatus;
use App\Enums\Taste\SwipeVerdict;
use App\Models\Taste\Design;
use App\Models\Taste\EvaluationSession;
use App\Models\Taste\Profile;
use App\Models\Taste\Project;
use App\Models\Taste\Swipe;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EvaluationSession>
 */
class EvaluationSessionFactory extends Factory
{
    protected $model = EvaluationSession::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'project_id' => Project::factory(),
            'swiper_type' => User::class,
            'swiper_id' => User::factory(),
            'status' => SessionStatus::Running,
            'start_mode' => SessionStartMode::Blank,
            'start_from_profile_id' => null,
            'taxonomy_version' => 1,
            'feature_space_hash' => sha1('v1-taxonomy'),
            'seed' => $this->faker->numberBetween(1000, 999999),
            'posterior' => [
                'mean' => [
                    'bias' => 0.12,
                    'visual_style:editorial' => 0.85,
                    'visual_style:corporate_clean' => -0.74,
                    'density' => -0.45,
                    'type_primary:serif' => 0.68,
                ],
                'variance' => [
                    'bias' => 0.42,
                    'visual_style:editorial' => 0.21,
                    'visual_style:corporate_clean' => 0.24,
                    'density' => 0.30,
                    'type_primary:serif' => 0.19,
                ],
                'taxonomy_version' => 1,
            ],
            'round' => 1,
            'round_queue' => [],
            'convergence' => [
                'confidence' => 0.64,
                'settled_share' => 0.50,
                'rolling_accuracy' => 0.80,
                'estimated_remaining' => 14,
                'converged' => false,
            ],
            'flags' => [
                'mixed_taste' => false,
            ],
            'settings' => config('taste.evaluation', []),
            'concluded_at' => null,
            'archived_at' => null,
            'archived_by' => null,
            'archived_reason' => null,
        ];
    }

    public function concluded(): static
    {
        return $this->state(fn (): array => [
            'status' => SessionStatus::Concluded,
            'concluded_at' => now()->subMinutes(10),
            'convergence' => [
                'confidence' => 0.91,
                'settled_share' => 0.88,
                'rolling_accuracy' => 0.87,
                'estimated_remaining' => 0,
                'converged' => true,
            ],
        ]);
    }

    public function archived(?User $archivedBy = null, string $reason = 'Reset by designer'): static
    {
        return $this->state(fn (): array => [
            'status' => SessionStatus::Archived,
            'archived_at' => now()->subHour(),
            'archived_by' => $archivedBy?->id ?? User::factory(),
            'archived_reason' => $reason,
        ]);
    }

    public function fromProfile(Profile $profile, SessionStartMode $mode = SessionStartMode::FromProject): static
    {
        return $this->state(fn (): array => [
            'start_mode' => $mode,
            'start_from_profile_id' => $profile->id,
        ]);
    }

    public function withSwipes(int $count = 10): static
    {
        return $this->afterCreating(function (EvaluationSession $session) use ($count): void {
            $verdicts = [
                SwipeVerdict::Like,
                SwipeVerdict::Like,
                SwipeVerdict::Dislike,
                SwipeVerdict::SuperLike,
                SwipeVerdict::Skip,
            ];

            for ($i = 0; $i < $count; $i++) {
                $design = Design::factory()->withCaptureAndAttributes()->create();
                $verdict = $verdicts[$i % count($verdicts)];

                Swipe::factory()
                    ->for($session, 'session')
                    ->for($design, 'design')
                    ->create([
                        'round' => intdiv($i, 10),
                        'position' => $i % 10,
                        'verdict' => $verdict,
                    ]);
            }
        });
    }
}
