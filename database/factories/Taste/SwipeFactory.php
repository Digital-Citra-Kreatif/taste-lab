<?php

declare(strict_types=1);

namespace Database\Factories\Taste;

use App\Enums\Taste\SwipeVerdict;
use App\Models\Taste\Design;
use App\Models\Taste\EvaluationSession;
use App\Models\Taste\Generation;
use App\Models\Taste\Swipe;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Swipe>
 */
class SwipeFactory extends Factory
{
    protected $model = Swipe::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'session_id' => EvaluationSession::factory(),
            'design_id' => Design::factory(),
            'generation_id' => null,
            'round' => 0,
            'position' => 0,
            'verdict' => $this->faker->randomElement([
                SwipeVerdict::Like,
                SwipeVerdict::Dislike,
                SwipeVerdict::SuperLike,
            ]),
            'chips' => $this->faker->randomElements(
                ['Layout', 'Typography', 'Colours', 'Spacing', 'Mood'],
                $this->faker->numberBetween(0, 2),
            ),
            'comment' => $this->faker->boolean(30) ? 'Strong editorial serif headline and calm whitespace.' : null,
            'parsed_signals' => null,
            'dwell_ms' => $this->faker->numberBetween(1200, 9500),
            'expanded' => $this->faker->boolean(25),
            'viewed_mobile' => $this->faker->boolean(15),
            'predicted_p' => $this->faker->randomFloat(3, 0.15, 0.90),
            'posterior_before' => [
                'mean' => ['bias' => 0.0, 'visual_style:editorial' => 0.4],
                'variance' => ['bias' => 0.9, 'visual_style:editorial' => 0.6],
            ],
            'undone_at' => null,
        ];
    }

    public function undone(): static
    {
        return $this->state(fn (): array => [
            'undone_at' => now(),
        ]);
    }

    public function forGeneration(Generation $generation): static
    {
        return $this->state(fn (): array => [
            'design_id' => null,
            'generation_id' => $generation->id,
        ]);
    }
}
