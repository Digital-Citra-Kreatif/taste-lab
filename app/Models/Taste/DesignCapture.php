<?php

declare(strict_types=1);

namespace App\Models\Taste;

use Database\Factories\Taste\DesignCaptureFactory;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $design_id
 * @property Carbon|null $captured_at
 * @property string|null $fold_path
 * @property string|null $full_path
 * @property string|null $mobile_path
 * @property string|null $thumb_path
 * @property string|null $blurhash
 * @property string|null $html_path
 * @property array<string, mixed>|null $branding
 * @property array<string, mixed>|null $measured
 * @property array<string, mixed>|null $firecrawl_meta
 * @property bool $full_truncated
 * @property string|null $provenance
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class DesignCapture extends Model
{
    /** @use HasFactory<DesignCaptureFactory> */
    use HasFactory;

    use HasUlids;

    protected $table = 'taste_design_captures';

    /** @var array<string, mixed> */
    protected $attributes = [
        'full_truncated' => false,
    ];

    protected $fillable = [
        'design_id',
        'captured_at',
        'fold_path',
        'full_path',
        'mobile_path',
        'thumb_path',
        'blurhash',
        'html_path',
        'branding',
        'measured',
        'firecrawl_meta',
        'full_truncated',
        'provenance',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'captured_at' => 'datetime',
            'branding' => 'array',
            'measured' => 'array',
            'firecrawl_meta' => 'array',
            'full_truncated' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<Design, $this>
     */
    public function design(): BelongsTo
    {
        return $this->belongsTo(Design::class, 'design_id');
    }

    /**
     * @return HasMany<DesignAttribute, $this>
     */
    public function attributes(): HasMany
    {
        return $this->hasMany(DesignAttribute::class, 'capture_id');
    }

    /**
     * @return HasMany<DesignEmbedding, $this>
     */
    public function embeddings(): HasMany
    {
        return $this->hasMany(DesignEmbedding::class, 'capture_id');
    }
}
