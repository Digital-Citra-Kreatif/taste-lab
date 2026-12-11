<?php

declare(strict_types=1);

namespace App\Models\Taste;

use App\Enums\Taste\AttributeSource;
use Database\Factories\Taste\DesignAttributeFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $design_id
 * @property string|null $capture_id
 * @property string $attribute_key
 * @property int $taxonomy_version
 * @property AttributeSource $source
 * @property array<string, float|int>|null $distribution
 * @property string|null $value
 * @property float|null $confidence
 * @property string|null $model
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class DesignAttribute extends Model
{
    /** @use HasFactory<DesignAttributeFactory> */
    use HasFactory;

    use HasUlids;

    protected $table = 'taste_design_attributes';

    /** @var array<string, mixed> */
    protected $attributes = [
        'taxonomy_version' => 1,
    ];

    protected $fillable = [
        'design_id',
        'capture_id',
        'attribute_key',
        'taxonomy_version',
        'source',
        'distribution',
        'value',
        'confidence',
        'model',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'taxonomy_version' => 'integer',
            'source' => AttributeSource::class,
            'distribution' => 'array',
            'confidence' => 'float',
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
     * @return BelongsTo<DesignCapture, $this>
     */
    public function capture(): BelongsTo
    {
        return $this->belongsTo(DesignCapture::class, 'capture_id');
    }

    /**
     * @param  Builder<static>  $query
     */
    public function scopeForVersion(Builder $query, int $version): void
    {
        $query->where('taxonomy_version', $version);
    }

    /**
     * @param  Builder<static>  $query
     */
    public function scopeSource(Builder $query, AttributeSource $source): void
    {
        $query->where('source', $source->value);
    }
}
