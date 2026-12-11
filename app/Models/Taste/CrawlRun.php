<?php

declare(strict_types=1);

namespace App\Models\Taste;

use App\Enums\Taste\CrawlRunStatus;
use Database\Factories\Taste\CrawlRunFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $source_id
 * @property CrawlRunStatus $status
 * @property array<string, mixed>|null $stats
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property string|null $error
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class CrawlRun extends Model
{
    /** @use HasFactory<CrawlRunFactory> */
    use HasFactory;

    use HasUlids;

    protected $table = 'taste_crawl_runs';

    /** @var array<string, mixed> */
    protected $attributes = [
        'status' => CrawlRunStatus::Pending->value,
    ];

    protected $fillable = [
        'source_id',
        'status',
        'stats',
        'started_at',
        'finished_at',
        'error',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => CrawlRunStatus::class,
            'stats' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Source, $this>
     */
    public function source(): BelongsTo
    {
        return $this->belongsTo(Source::class, 'source_id');
    }

    /**
     * @param  Builder<static>  $query
     */
    public function scopeStatus(Builder $query, CrawlRunStatus $status): void
    {
        $query->where('status', $status->value);
    }
}
