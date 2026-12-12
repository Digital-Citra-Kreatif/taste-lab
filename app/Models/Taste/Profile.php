<?php

declare(strict_types=1);

namespace App\Models\Taste;

use App\Enums\Taste\ProfileStatus;
use App\Models\User;
use Database\Factories\Taste\ProfileFactory;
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
 * @property string $session_id
 * @property int $version
 * @property ProfileStatus $status
 * @property array<string, mixed>|null $export
 * @property array<string, mixed>|null $writer_output
 * @property string|null $narrative_md
 * @property bool $narrative_edited
 * @property array<string, mixed>|null $overrides
 * @property array<string, mixed>|null $effective_weights
 * @property int|null $evidence_revision
 * @property bool $draft_stale
 * @property array<string, mixed>|null $claim_reviews
 * @property list<string>|null $pinned_design_ids
 * @property list<string>|null $excluded_design_ids
 * @property string|null $notes
 * @property int|null $confirmed_by
 * @property Carbon|null $confirmed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Profile extends Model
{
    /** @use HasFactory<ProfileFactory> */
    use HasFactory;

    use HasUlids;

    protected $table = 'taste_profiles';

    /** @var array<string, mixed> */
    protected $attributes = [
        'version' => 1,
        'status' => ProfileStatus::Draft->value,
        'narrative_edited' => false,
    ];

    protected $fillable = [
        'project_id',
        'session_id',
        'version',
        'status',
        'export',
        'writer_output',
        'narrative_md',
        'narrative_edited',
        'overrides',
        'effective_weights',
        'evidence_revision',
        'draft_stale',
        'claim_reviews',
        'pinned_design_ids',
        'excluded_design_ids',
        'notes',
        'confirmed_by',
        'confirmed_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'status' => ProfileStatus::class,
            'export' => 'array',
            'writer_output' => 'array',
            'narrative_edited' => 'boolean',
            'overrides' => 'array',
            'effective_weights' => 'array',
            'evidence_revision' => 'integer',
            'draft_stale' => 'boolean',
            'claim_reviews' => 'array',
            'pinned_design_ids' => 'array',
            'excluded_design_ids' => 'array',
            'confirmed_at' => 'datetime',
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
     * @return BelongsTo<EvaluationSession, $this>
     */
    public function session(): BelongsTo
    {
        return $this->belongsTo(EvaluationSession::class, 'session_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function confirmedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    /**
     * @return HasMany<Generation, $this>
     */
    public function generations(): HasMany
    {
        return $this->hasMany(Generation::class, 'profile_id');
    }

    /**
     * @param  Builder<static>  $query
     */
    public function scopeConfirmed(Builder $query): void
    {
        $query->where('status', ProfileStatus::Confirmed->value);
    }

    /**
     * @param  Builder<static>  $query
     */
    public function scopeDraft(Builder $query): void
    {
        $query->where('status', ProfileStatus::Draft->value);
    }
}
