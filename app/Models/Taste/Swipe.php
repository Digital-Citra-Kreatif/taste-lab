<?php

declare(strict_types=1);

namespace App\Models\Taste;

use App\Casts\Taste\CompressedJsonCast;
use App\Enums\Taste\SwipeKind;
use App\Enums\Taste\SwipeVerdict;
use Database\Factories\Taste\SwipeFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $session_id
 * @property string|null $design_id
 * @property string|null $generation_id
 * @property SwipeKind $kind
 * @property int|null $evidence_sequence
 * @property string|null $selection_role
 * @property string|null $capture_id
 * @property string|null $feature_space_hash
 * @property array<string, mixed>|null $feature_vector
 * @property int $revision_before
 * @property int $round
 * @property int $position
 * @property SwipeVerdict $verdict
 * @property list<string>|null $chips
 * @property string|null $comment
 * @property array<string, mixed>|null $parsed_signals
 * @property int|null $dwell_ms
 * @property bool $expanded
 * @property bool $viewed_mobile
 * @property float|null $predicted_p
 * @property array<string, mixed>|null $posterior_before
 * @property Carbon|null $undone_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Swipe extends Model
{
    /** @use HasFactory<SwipeFactory> */
    use HasFactory;

    use HasUlids;

    protected $table = 'taste_swipes';

    /** @var array<string, mixed> */
    protected $attributes = [
        'kind' => SwipeKind::Swipe->value,
        'round' => 0,
        'position' => 0,
        'expanded' => false,
        'viewed_mobile' => false,
        'revision_before' => 0,
    ];

    protected $fillable = [
        'session_id',
        'design_id',
        'generation_id',
        'kind',
        'evidence_sequence',
        'selection_role',
        'capture_id',
        'feature_space_hash',
        'feature_vector',
        'revision_before',
        'round',
        'position',
        'verdict',
        'chips',
        'comment',
        'parsed_signals',
        'dwell_ms',
        'expanded',
        'viewed_mobile',
        'predicted_p',
        'posterior_before',
        'undone_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => SwipeKind::class,
            'evidence_sequence' => 'integer',
            'revision_before' => 'integer',
            'feature_vector' => CompressedJsonCast::class,
            'round' => 'integer',
            'position' => 'integer',
            'verdict' => SwipeVerdict::class,
            'chips' => 'array',
            'parsed_signals' => 'array',
            'dwell_ms' => 'integer',
            'expanded' => 'boolean',
            'viewed_mobile' => 'boolean',
            'predicted_p' => 'float',
            'posterior_before' => CompressedJsonCast::class,
            'undone_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<EvaluationSession, $this>
     */
    public function session(): BelongsTo
    {
        return $this->belongsTo(EvaluationSession::class, 'session_id');
    }

    /**
     * @return BelongsTo<Design, $this>
     */
    public function design(): BelongsTo
    {
        return $this->belongsTo(Design::class, 'design_id');
    }

    /**
     * @return BelongsTo<Generation, $this>
     */
    public function generation(): BelongsTo
    {
        return $this->belongsTo(Generation::class, 'generation_id');
    }

    /**
     * @return BelongsTo<DesignCapture, $this>
     */
    public function capture(): BelongsTo
    {
        return $this->belongsTo(DesignCapture::class, 'capture_id');
    }

    /**
     * @param  Builder<static>  $query
     */
    public function scopeSwipeKind(Builder $query): void
    {
        $query->where('kind', SwipeKind::Swipe->value);
    }

    /**
     * @param  Builder<static>  $query
     */
    public function scopeGenerationKind(Builder $query): void
    {
        $query->where('kind', SwipeKind::Generation->value);
    }

    /**
     * @param  Builder<static>  $query
     */
    public function scopeNotUndone(Builder $query): void
    {
        $query->whereNull('undone_at');
    }

    /**
     * @param  Builder<static>  $query
     */
    public function scopeUndone(Builder $query): void
    {
        $query->whereNotNull('undone_at');
    }

    /**
     * @param  Builder<static>  $query
     */
    public function scopeInRound(Builder $query, int $round): void
    {
        $query->where('round', $round);
    }
}
