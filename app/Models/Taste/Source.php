<?php

declare(strict_types=1);

namespace App\Models\Taste;

use App\Enums\Taste\SourceKind;
use Database\Factories\Taste\SourceFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $name
 * @property SourceKind $kind
 * @property array<string, mixed>|null $config
 * @property bool $active
 * @property Carbon|null $last_crawled_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Source extends Model
{
    /** @use HasFactory<SourceFactory> */
    use HasFactory;

    use HasUlids;

    protected $table = 'taste_sources';

    /** @var array<string, mixed> */
    protected $attributes = [
        'active' => true,
    ];

    protected $fillable = [
        'name',
        'kind',
        'config',
        'active',
        'last_crawled_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => SourceKind::class,
            'config' => 'array',
            'active' => 'boolean',
            'last_crawled_at' => 'datetime',
        ];
    }

    /**
     * @return HasMany<CrawlRun, $this>
     */
    public function crawlRuns(): HasMany
    {
        return $this->hasMany(CrawlRun::class, 'source_id');
    }

    /**
     * @return HasMany<Design, $this>
     */
    public function designs(): HasMany
    {
        return $this->hasMany(Design::class, 'source_id');
    }

    /**
     * @param  Builder<static>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->where('active', true);
    }
}
