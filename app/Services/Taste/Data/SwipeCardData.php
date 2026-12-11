<?php

declare(strict_types=1);

namespace App\Services\Taste\Data;

use Illuminate\Contracts\Support\Arrayable;
use JsonSerializable;

/**
 * @implements Arrayable<string, mixed>
 */
final readonly class SwipeCardData implements Arrayable, JsonSerializable
{
    public function __construct(
        public string $designId,
        public ?string $captureId,
        public ?string $foldUrl,
        public ?string $fullUrl,
        public ?string $mobileUrl,
        public ?string $thumbUrl,
        public ?string $blurhash,
        public bool $fullTruncated,
        public ?string $headlineSummary,
        public SwipeCardSourceData $source,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'design_id' => $this->designId,
            'capture_id' => $this->captureId,
            'fold_url' => $this->foldUrl,
            'full_url' => $this->fullUrl,
            'mobile_url' => $this->mobileUrl,
            'thumb_url' => $this->thumbUrl,
            'blurhash' => $this->blurhash,
            'full_truncated' => $this->fullTruncated,
            'headline_summary' => $this->headlineSummary,
            'source' => $this->source->toArray(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
