<?php

declare(strict_types=1);

namespace Database\Factories\Taste;

use App\Enums\Taste\ProfileStatus;
use App\Models\Taste\EvaluationSession;
use App\Models\Taste\Profile;
use App\Models\Taste\Project;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Profile>
 */
class ProfileFactory extends Factory
{
    protected $model = Profile::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'project_id' => Project::factory(),
            'session_id' => EvaluationSession::factory(),
            'version' => 1,
            'status' => ProfileStatus::Draft,
            'export' => [
                'likes' => [
                    ['attribute' => 'type_primary', 'value' => 'serif', 'strength' => 0.82, 'confidence' => 0.92],
                    ['attribute' => 'visual_style', 'value' => 'editorial', 'strength' => 0.78, 'confidence' => 0.90],
                ],
                'dislikes' => [
                    ['attribute' => 'ornament_stat_boxes', 'value' => 'yes', 'strength' => 0.75, 'confidence' => 0.88],
                ],
                'neutral' => [
                    ['attribute' => 'corners'],
                ],
                'unclear' => [],
            ],
            'writer_output' => [
                'summary' => 'Favours calm editorial serif compositions with warm paper surfaces and generous spacing.',
                'directions' => [
                    ['name' => 'Warm editorial', 'share' => 1.0],
                ],
                'likes' => [
                    [
                        'attribute' => 'type_primary',
                        'value' => 'serif',
                        'strength' => 0.82,
                        'confidence' => 0.92,
                        'why' => 'Consistent preference for high-contrast editorial serifs.',
                        'evidence' => [],
                    ],
                ],
                'dislikes' => [
                    [
                        'attribute' => 'ornament_stat_boxes',
                        'value' => 'yes',
                        'strength' => 0.75,
                        'confidence' => 0.88,
                        'why' => 'Rejected SaaS pages featuring numeric KPI boxes.',
                        'evidence' => [],
                    ],
                ],
                'neutral' => [
                    ['attribute' => 'corners', 'note' => 'Consistent across sharp and subtle radii.'],
                ],
                'unclear' => [],
                'tensions' => ['Likes dramatic headline scale while keeping overall density airy.'],
                'tokens_direction' => [
                    'type' => 'High-contrast serif display paired with clean sans body.',
                    'palette' => 'Warm ivory canvas, charcoal ink, muted ochre accent.',
                    'spacing' => 'Generous vertical rhythm and wide outer gutters.',
                    'radius' => 'Sharp 0-4px containers.',
                    'imagery' => 'Candid editorial photography with natural light.',
                ],
                'do' => ['Use generous margins and deliberate typographic hierarchy.'],
                'dont' => ['Avoid equal 3-up card grids, stat boxes, and pill badges.'],
                'narrative_md' => "This project leans unmistakably toward quiet editorial craft.\n\nWarm surfaces, crisp serifs, and asymmetric framing consistently outperformed busy SaaS patterns.",
            ],
            'narrative_md' => "This project leans unmistakably toward quiet editorial craft.\n\nWarm surfaces, crisp serifs, and asymmetric framing consistently outperformed busy SaaS patterns.",
            'narrative_edited' => false,
            'overrides' => [],
            'effective_weights' => [
                'type_primary:serif' => 0.82,
                'visual_style:editorial' => 0.78,
                'ornament_stat_boxes' => -0.75,
            ],
            'pinned_design_ids' => [],
            'excluded_design_ids' => [],
            'notes' => null,
            'confirmed_by' => null,
            'confirmed_at' => null,
        ];
    }

    public function confirmed(?User $user = null): static
    {
        return $this->state(fn (): array => [
            'status' => ProfileStatus::Confirmed,
            'confirmed_by' => $user?->id ?? User::factory(),
            'confirmed_at' => now(),
        ]);
    }

    public function superseded(): static
    {
        return $this->state(fn (): array => [
            'status' => ProfileStatus::Superseded,
        ]);
    }
}
