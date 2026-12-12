<?php

declare(strict_types=1);

namespace App\Models\Taste;

use App\Enums\Taste\GenerationKind;
use App\Enums\Taste\GenerationStatus;
use Database\Factories\Taste\GenerationFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $project_id
 * @property string|null $profile_id
 * @property GenerationKind $kind
 * @property string|null $parent_id
 * @property GenerationStatus $status
 * @property list<string>|null $reference_ids
 * @property array<string, mixed>|null $trait_map
 * @property array<string, mixed>|null $output
 * @property string|null $html_path
 * @property array<string, mixed>|null $screenshots
 * @property array<string, mixed>|null $clone_check
 * @property string|null $tier
 * @property string|null $model
 * @property float|null $cost_usd
 * @property string|null $error
 * @property string|null $idempotency_key
 * @property int|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Generation extends Model
{
    /** @use HasFactory<GenerationFactory> */
    use HasFactory;

    use HasUlids;

    protected $table = 'taste_generations';

    /** @var array<string, mixed> */
    protected $attributes = [
        'status' => GenerationStatus::Pending->value,
    ];

    protected $fillable = [
        'project_id',
        'profile_id',
        'kind',
        'parent_id',
        'status',
        'reference_ids',
        'trait_map',
        'output',
        'html_path',
        'screenshots',
        'clone_check',
        'tier',
        'model',
        'cost_usd',
        'error',
        'idempotency_key',
        'created_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => GenerationKind::class,
            'status' => GenerationStatus::class,
            'reference_ids' => 'array',
            'trait_map' => 'array',
            'output' => 'array',
            'screenshots' => 'array',
            'clone_check' => 'array',
            'cost_usd' => 'float',
        ];
    }

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class, 'project_id');
    }

    /**
     * @return BelongsTo<Profile, $this>
     */
    public function profile(): BelongsTo
    {
        return $this->belongsTo(Profile::class, 'profile_id');
    }

    /**
     * @return BelongsTo<Generation, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /**
     * @return HasMany<Generation, $this>
     */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    /**
     * @return HasMany<Swipe, $this>
     */
    public function swipes(): HasMany
    {
        return $this->hasMany(Swipe::class, 'generation_id');
    }

    /**
     * @param  Builder<static>  $query
     */
    public function scopeKind(Builder $query, GenerationKind $kind): void
    {
        $query->where('kind', $kind->value);
    }

    /**
     * @param  Builder<static>  $query
     */
    public function scopeCompleted(Builder $query): void
    {
        $query->where('status', GenerationStatus::Completed->value);
    }
}
