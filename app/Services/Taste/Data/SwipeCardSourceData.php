<?php

declare(strict_types=1);

namespace App\Services\Taste\Data;

use Illuminate\Contracts\Support\Arrayable;
use JsonSerializable;

/**
 * @implements Arrayable<string, mixed>
 */
final readonly class SwipeCardSourceData implements Arrayable, JsonSerializable
{
    public function __construct(
        public ?string $siteName,
        public string $url,
        public ?string $sourceName,
        public ?string $industry,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'site_name' => $this->siteName,
            'url' => $this->url,
            'source_name' => $this->sourceName,
            'industry' => $this->industry,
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
