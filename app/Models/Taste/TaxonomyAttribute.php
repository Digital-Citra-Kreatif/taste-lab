<?php

declare(strict_types=1);

namespace App\Models\Taste;

use App\Enums\Taste\AttributeKind;
use Database\Factories\Taste\TaxonomyAttributeFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $key
 * @property int $version
 * @property string $group
 * @property AttributeKind $kind
 * @property string $label
 * @property array<string, string>|null $options
 * @property array<string, mixed>|null $scale
 * @property string|null $jev_instructions
 * @property array<string, string>|null $jev_criteria
 * @property bool $in_preference_model
 * @property bool $core
 * @property int $sort
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class TaxonomyAttribute extends Model
{
    /** @use HasFactory<TaxonomyAttributeFactory> */
    use HasFactory;

    use HasUlids;

    protected $table = 'taste_taxonomy_attributes';

    /** @var array<string, mixed> */
    protected $attributes = [
        'version' => 1,
        'in_preference_model' => true,
        'core' => false,
        'sort' => 0,
    ];

    protected $fillable = [
        'key',
        'version',
        'group',
        'kind',
        'label',
        'options',
        'scale',
        'jev_instructions',
        'jev_criteria',
        'in_preference_model',
        'core',
        'sort',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'kind' => AttributeKind::class,
            'options' => 'array',
            'scale' => 'array',
            'jev_criteria' => 'array',
            'in_preference_model' => 'boolean',
            'core' => 'boolean',
            'sort' => 'integer',
        ];
    }

    /**
     * @param  Builder<static>  $query
     */
    public function scopeForVersion(Builder $query, int $version): void
    {
        $query->where('version', $version);
    }

    /**
     * @param  Builder<static>  $query
     */
    public function scopeInPreferenceModel(Builder $query): void
    {
        $query->where('in_preference_model', true);
    }

    /**
     * @param  Builder<static>  $query
     */
    public function scopeCore(Builder $query): void
    {
        $query->where('core', true);
    }

    /**
     * @param  Builder<static>  $query
     */
    public function scopeOrdered(Builder $query): void
    {
        $query->orderBy('sort')->orderBy('key');
    }
}
