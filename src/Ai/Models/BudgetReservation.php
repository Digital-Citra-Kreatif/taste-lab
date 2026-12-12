<?php

declare(strict_types=1);

namespace TasteLab\Ai\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Estimated AI spend reserved atomically before a call and settled with the
 * actual cost afterwards (see BudgetGuard::reserve()/settle()).
 *
 * @property string $id
 * @property string $scope
 * @property string|null $project_id
 * @property float $estimated_usd
 * @property float|null $actual_usd
 * @property string $state
 * @property string|null $ai_call_id
 * @property Carbon|null $expires_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
final class BudgetReservation extends Model
{
    use HasUlids;

    public const string STATE_PENDING = 'pending';

    public const string STATE_SETTLED = 'settled';

    public const string STATE_RELEASED = 'released';

    protected $table = 'taste_budget_reservations';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'estimated_usd' => 'float',
            'actual_usd' => 'float',
            'expires_at' => 'datetime',
        ];
    }

    public function isPendingAndUnexpired(): bool
    {
        return $this->state === self::STATE_PENDING
            && ($this->expires_at === null || $this->expires_at->isFuture());
    }
}
