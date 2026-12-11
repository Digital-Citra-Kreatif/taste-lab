<?php

declare(strict_types=1);

namespace TasteLab\Ai\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

/**
 * Recorded AI API call attempt across tiers, Decisions API, and embeddings (SPEC §11.4).
 *
 * @property string $id
 * @property string $task
 * @property string $scope
 * @property string $tier
 * @property string $provider
 * @property string $model
 * @property int $attempt
 * @property bool $success
 * @property int|null $status_code
 * @property string|null $error_class
 * @property string|null $error_message
 * @property int $input_tokens
 * @property int $output_tokens
 * @property int|null $cached_tokens
 * @property float|null $cost_usd
 * @property int $latency_ms
 * @property string|null $related_type
 * @property string|null $related_id
 * @property string|null $project_id
 * @property bool $uncalibrated
 * @property string|null $prompt_body
 * @property string|null $response_body
 * @property array<string, mixed>|null $meta
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
final class AiCall extends Model
{
    use HasUlids;

    public const string SCOPE_CURATION = 'curation';

    public const string SCOPE_CREATE = 'create';

    public const string SCOPE_EVALUATION = 'evaluation';

    public const string SCOPE_OTHER = 'other';

    protected $table = 'taste_ai_calls';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'attempt' => 'integer',
            'success' => 'boolean',
            'status_code' => 'integer',
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
            'cached_tokens' => 'integer',
            'cost_usd' => 'float',
            'latency_ms' => 'integer',
            'uncalibrated' => 'boolean',
            'meta' => 'array',
        ];
    }

    /** @return MorphTo<Model, $this> */
    public function related(): MorphTo
    {
        return $this->morphTo();
    }

    /** @param Builder<self> $query */
    public function scopeCuration(Builder $query): void
    {
        $query->where('scope', self::SCOPE_CURATION);
    }

    /** @param Builder<self> $query */
    public function scopeCreateEngine(Builder $query): void
    {
        $query->where('scope', self::SCOPE_CREATE);
    }
}
