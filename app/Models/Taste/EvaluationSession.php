<?php

declare(strict_types=1);

namespace App\Models\Taste;

use App\Casts\Taste\CompressedJsonCast;
use App\Enums\Taste\SessionStartMode;
use App\Enums\Taste\SessionStatus;
use App\Exceptions\Taste\ActiveSessionAlreadyExistsException;
use App\Models\User;
use Database\Factories\Taste\EvaluationSessionFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;
use TasteLab\PreferenceEngine\Convergence\StopReason;

/**
 * @property string $id
 * @property string $project_id
 * @property string|null $swiper_type
 * @property string|int|null $swiper_id
 * @property SessionStatus $status
 * @property SessionStartMode $start_mode
 * @property string|null $start_from_profile_id
 * @property int $taxonomy_version
 * @property string|null $feature_space_hash
 * @property int|null $seed
 * @property array<string, mixed>|null $posterior
 * @property array<string, mixed>|null $initial_posterior
 * @property int $evidence_revision
 * @property StopReason|null $stop_reason
 * @property int $round
 * @property list<string>|null $round_queue
 * @property array<string, mixed>|null $convergence
 * @property array<string, mixed>|null $flags
 * @property array<string, mixed>|null $settings
 * @property Carbon|null $concluded_at
 * @property Carbon|null $archived_at
 * @property int|null $archived_by
 * @property string|null $archived_reason
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class EvaluationSession extends Model
{
    /** @use HasFactory<EvaluationSessionFactory> */
    use HasFactory;

    use HasUlids;

    protected $table = 'taste_evaluation_sessions';

    /** @var array<string, mixed> */
    protected $attributes = [
        'status' => SessionStatus::Running->value,
        'start_mode' => SessionStartMode::Blank->value,
        'taxonomy_version' => 1,
        'round' => 0,
        'evidence_revision' => 0,
    ];

    protected $fillable = [
        'project_id',
        'swiper_type',
        'swiper_id',
        'status',
        'start_mode',
        'start_from_profile_id',
        'taxonomy_version',
        'feature_space_hash',
        'seed',
        'posterior',
        'initial_posterior',
        'evidence_revision',
        'stop_reason',
        'round',
        'round_queue',
        'convergence',
        'flags',
        'settings',
        'concluded_at',
        'archived_at',
        'archived_by',
        'archived_reason',
    ];

    protected static function booted(): void
    {
        static::saving(function (self $session): void {
            if (! $session->status->isActive()) {
                return;
            }

            $conflictExists = self::query()
                ->where('project_id', $session->project_id)
                ->active()
                ->when(
                    $session->exists,
                    fn (Builder $query): Builder => $query->whereKeyNot($session->getKey()),
                )
                ->exists();

            if ($conflictExists) {
                throw ActiveSessionAlreadyExistsException::forProject($session->project_id);
            }
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => SessionStatus::class,
            'start_mode' => SessionStartMode::class,
            'taxonomy_version' => 'integer',
            'seed' => 'integer',
            'posterior' => 'array',
            'initial_posterior' => CompressedJsonCast::class,
            'evidence_revision' => 'integer',
            'stop_reason' => StopReason::class,
            'round' => 'integer',
            'round_queue' => 'array',
            'convergence' => 'array',
            'flags' => 'array',
            'settings' => 'array',
            'concluded_at' => 'datetime',
            'archived_at' => 'datetime',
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
     * @return MorphTo<Model, $this>
     */
    public function swiper(): MorphTo
    {
        return $this->morphTo('swiper');
    }

    /**
     * @return BelongsTo<Profile, $this>
     */
    public function startFromProfile(): BelongsTo
    {
        return $this->belongsTo(Profile::class, 'start_from_profile_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function archivedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'archived_by');
    }

    /**
     * @return HasMany<Swipe, $this>
     */
    public function swipes(): HasMany
    {
        return $this->hasMany(Swipe::class, 'session_id');
    }

    /**
     * @return HasMany<Profile, $this>
     */
    public function profiles(): HasMany
    {
        return $this->hasMany(Profile::class, 'session_id');
    }

    /**
     * @param  Builder<static>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->whereIn('status', [
            SessionStatus::Running->value,
            SessionStatus::Concluded->value,
        ]);
    }

    /**
     * @param  Builder<static>  $query
     */
    public function scopeRunning(Builder $query): void
    {
        $query->where('status', SessionStatus::Running->value);
    }

    /**
     * @param  Builder<static>  $query
     */
    public function scopeArchived(Builder $query): void
    {
        $query->where('status', SessionStatus::Archived->value);
    }
}
