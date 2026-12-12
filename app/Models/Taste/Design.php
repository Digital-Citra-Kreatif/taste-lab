<?php

declare(strict_types=1);

namespace App\Models\Taste;

use App\Enums\Taste\DesignStatus;
use App\Enums\Taste\SourceKind;
use Database\Factories\Taste\DesignFactory;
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
 * @property string $url
 * @property string|null $site_name
 * @property string|null $source_id
 * @property SourceKind|null $source_kind
 * @property DesignStatus $status
 * @property string|null $duplicate_of_id
 * @property string|null $current_capture_id
 * @property string|null $description
 * @property string|null $headline_summary
 * @property array<string, mixed>|null $quality
 * @property string|null $industry
 * @property string|null $notes
 * @property string|null $provenance
 * @property Carbon|null $capture_failed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 */
class Design extends Model
{
    /** @use HasFactory<DesignFactory> */
    use HasFactory;

    use HasUlids;
    use SoftDeletes;

    protected $table = 'taste_designs';

    /** @var array<string, mixed> */
    protected $attributes = [
        'status' => DesignStatus::Pending->value,
    ];

    protected $fillable = [
        'url',
        'site_name',
        'source_id',
        'source_kind',
        'status',
        'duplicate_of_id',
        'current_capture_id',
        'description',
        'headline_summary',
        'quality',
        'industry',
        'notes',
        'provenance',
        'capture_failed_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'source_kind' => SourceKind::class,
            'status' => DesignStatus::class,
            'quality' => 'array',
            'capture_failed_at' => 'datetime',
        ];
    }

    public static function normalizeUrl(string $url): string
    {
        $trimmed = trim($url);
        $parts = parse_url($trimmed);

        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            return $trimmed;
        }

        $scheme = strtolower($parts['scheme']);
        $host = strtolower($parts['host']);
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';

        if (($scheme === 'http' && $port === ':80') || ($scheme === 'https' && $port === ':443')) {
            $port = '';
        }

        $path = $parts['path'] ?? '';
        $path = rtrim($path, '/');

        $query = isset($parts['query']) && $parts['query'] !== '' ? '?'.$parts['query'] : '';

        return "{$scheme}://{$host}{$port}{$path}{$query}";
    }

    /**
     * @return BelongsTo<Source, $this>
     */
    public function source(): BelongsTo
    {
        return $this->belongsTo(Source::class, 'source_id');
    }

    /**
     * @return BelongsTo<Design, $this>
     */
    public function duplicateOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'duplicate_of_id');
    }

    /**
     * @return HasMany<Design, $this>
     */
    public function duplicates(): HasMany
    {
        return $this->hasMany(self::class, 'duplicate_of_id');
    }

    /**
     * @return BelongsTo<DesignCapture, $this>
     */
    public function currentCapture(): BelongsTo
    {
        return $this->belongsTo(DesignCapture::class, 'current_capture_id');
    }

    /**
     * @return HasMany<DesignCapture, $this>
     */
    public function captures(): HasMany
    {
        return $this->hasMany(DesignCapture::class, 'design_id');
    }

    /**
     * @return HasMany<DesignAttribute, $this>
     */
    public function attributes(): HasMany
    {
        return $this->hasMany(DesignAttribute::class, 'design_id');
    }

    /**
     * @return HasMany<DesignEmbedding, $this>
     */
    public function embeddings(): HasMany
    {
        return $this->hasMany(DesignEmbedding::class, 'design_id');
    }

    /**
     * @return HasMany<Swipe, $this>
     */
    public function swipes(): HasMany
    {
        return $this->hasMany(Swipe::class, 'design_id');
    }

    /**
     * @param  Builder<static>  $query
     */
    public function scopePublished(Builder $query): void
    {
        $query->where('status', DesignStatus::Published->value);
    }

    /**
     * @param  Builder<static>  $query
     */
    public function scopeInReview(Builder $query): void
    {
        $query->where('status', DesignStatus::Review->value);
    }

    /**
     * @param  Builder<static>  $query
     */
    public function scopeStatus(Builder $query, DesignStatus $status): void
    {
        $query->where('status', $status->value);
    }

    /**
     * @param  Builder<static>  $query
     */
    public function scopeIndustry(Builder $query, string $industry): void
    {
        $query->where('industry', $industry);
    }
}
