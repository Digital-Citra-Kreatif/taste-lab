<?php

declare(strict_types=1);

namespace App\Models\Taste;

use App\Enums\Taste\ProjectStatus;
use App\Models\User;
use Database\Factories\Taste\ProjectFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $name
 * @property string|null $client_name
 * @property string|null $brief
 * @property string|null $industry
 * @property int|null $owner_id
 * @property ProjectStatus $status
 * @property string|null $active_session_id
 * @property string|null $confirmed_profile_id
 * @property string|null $provenance
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 */
class Project extends Model
{
    /** @use HasFactory<ProjectFactory> */
    use HasFactory;

    use HasUlids;
    use SoftDeletes;

    protected $table = 'taste_projects';

    /** @var array<string, mixed> */
    protected $attributes = [
        'status' => ProjectStatus::Draft->value,
    ];

    protected $fillable = [
        'name',
        'client_name',
        'brief',
        'industry',
        'owner_id',
        'status',
        'active_session_id',
        'confirmed_profile_id',
        'provenance',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => ProjectStatus::class,
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /**
     * @return HasMany<EvaluationSession, $this>
     */
    public function sessions(): HasMany
    {
        return $this->hasMany(EvaluationSession::class, 'project_id');
    }

    /**
     * @return BelongsTo<EvaluationSession, $this>
     */
    public function activeSession(): BelongsTo
    {
        return $this->belongsTo(EvaluationSession::class, 'active_session_id');
    }

    /**
     * @return HasMany<Profile, $this>
     */
    public function profiles(): HasMany
    {
        return $this->hasMany(Profile::class, 'project_id');
    }

    /**
     * @return BelongsTo<Profile, $this>
     */
    public function confirmedProfile(): BelongsTo
    {
        return $this->belongsTo(Profile::class, 'confirmed_profile_id');
    }

    /**
     * @return HasMany<Generation, $this>
     */
    public function generations(): HasMany
    {
        return $this->hasMany(Generation::class, 'project_id');
    }

    /**
     * @param  Builder<static>  $query
     */
    public function scopeStatus(Builder $query, ProjectStatus $status): void
    {
        $query->where('status', $status->value);
    }
}
