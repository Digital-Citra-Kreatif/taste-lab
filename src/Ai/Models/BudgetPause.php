<?php

declare(strict_types=1);

namespace TasteLab\Ai\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A queued AI job paused because a budget cap was hit. The serialized job
 * payload is re-dispatched fresh at retry_at (see ResumeBudgetPausedJob),
 * so pausing never burns the job's attempts.
 *
 * @property string $id
 * @property string|null $scope
 * @property string|null $project_id
 * @property string $job_class
 * @property string $payload
 * @property Carbon $retry_at
 * @property string $state
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
final class BudgetPause extends Model
{
    use HasUlids;

    public const string STATE_PAUSED = 'paused';

    public const string STATE_RESUMED = 'resumed';

    public const string STATE_FAILED = 'failed';

    protected $table = 'taste_budget_pauses';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'retry_at' => 'datetime',
        ];
    }
}
