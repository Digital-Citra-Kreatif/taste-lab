<?php

declare(strict_types=1);

namespace Database\Factories\Taste;

use App\Enums\Taste\CrawlRunStatus;
use App\Models\Taste\CrawlRun;
use App\Models\Taste\Source;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CrawlRun>
 */
class CrawlRunFactory extends Factory
{
    protected $model = CrawlRun::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $startedAt = now()->subMinutes($this->faker->numberBetween(10, 120));

        return [
            'source_id' => Source::factory(),
            'status' => CrawlRunStatus::Completed,
            'stats' => [
                'urls_found' => 48,
                'queued' => 32,
                'skipped_existing' => 16,
                'failed' => 0,
            ],
            'started_at' => $startedAt,
            'finished_at' => (clone $startedAt)->addMinutes(4),
            'error' => null,
        ];
    }

    public function running(): static
    {
        return $this->state(fn (): array => [
            'status' => CrawlRunStatus::Running,
            'finished_at' => null,
        ]);
    }

    public function failed(string $message = 'Firecrawl timeout after 60s'): static
    {
        return $this->state(fn (): array => [
            'status' => CrawlRunStatus::Failed,
            'error' => $message,
        ]);
    }
}
