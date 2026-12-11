<?php

declare(strict_types=1);

namespace App\Models\Taste;

use App\Enums\Taste\EmbeddingKind;
use App\Support\Taste\EmbeddingVector;
use Database\Factories\Taste\DesignEmbeddingFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

/**
 * @property string $id
 * @property string $design_id
 * @property string|null $capture_id
 * @property EmbeddingKind $kind
 * @property string $model
 * @property int $dims
 * @property string $vector
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class DesignEmbedding extends Model
{
    /** @use HasFactory<DesignEmbeddingFactory> */
    use HasFactory;

    use HasUlids;

    protected $table = 'taste_design_embeddings';

    protected $fillable = [
        'design_id',
        'capture_id',
        'kind',
        'model',
        'dims',
        'vector',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => EmbeddingKind::class,
            'dims' => 'integer',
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

    public function toVector(): EmbeddingVector
    {
        return EmbeddingVector::fromBinary($this->vector, $this->dims);
    }

    public function fillFromVector(EmbeddingVector $vector): self
    {
        $this->dims = $vector->dims();
        $this->vector = $vector->toBinary();

        return $this;
    }

    public function cosineSimilarityWith(self $other): float
    {
        if ($this->model !== $other->model) {
            throw new InvalidArgumentException(sprintf(
                'Cannot compare embeddings from different models (%s vs %s).',
                $this->model,
                $other->model,
            ));
        }

        return $this->toVector()->cosine($other->toVector());
    }

    /**
     * @param  Builder<static>  $query
     */
    public function scopeKind(Builder $query, EmbeddingKind $kind): void
    {
        $query->where('kind', $kind->value);
    }

    /**
     * @param  Builder<static>  $query
     */
    public function scopeForModel(Builder $query, string $model): void
    {
        $query->where('model', $model);
    }
}
