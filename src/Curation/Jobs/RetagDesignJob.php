<?php

declare(strict_types=1);

namespace TasteLab\Curation\Jobs;

use App\Enums\Taste\AttributeSource;
use App\Models\Taste\Design;
use App\Models\Taste\DesignAttribute;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use TasteLab\Ai\Jobs\Middleware\EnforceAiBudget;
use TasteLab\Ai\Models\AiCall;
use TasteLab\Curation\Services\TaggingService;

/**
 * Re-tags affected attributes for a single design on taxonomy version change,
 * copying unchanged attributes forward without extra AI calls (SPEC §6.3).
 */
final class RetagDesignJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 4;

    /**
     * @param  list<string>  $affectedAttributeKeys
     */
    public function __construct(
        public readonly string $designId,
        public readonly int $fromVersion,
        public readonly int $toVersion,
        public readonly array $affectedAttributeKeys,
        public readonly bool $force = false,
    ) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [15, 60, 180];
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [new EnforceAiBudget(AiCall::SCOPE_CURATION)];
    }

    public function handle(TaggingService $tagging): void
    {
        $design = Design::query()->find($this->designId);
        if (! $design instanceof Design || $design->currentCapture === null) {
            return;
        }

        if ($this->fromVersion > 0 && $this->fromVersion !== $this->toVersion) {
            $tagging->carryForwardUnchanged(
                design: $design,
                fromVersion: $this->fromVersion,
                toVersion: $this->toVersion,
                affectedKeys: $this->affectedAttributeKeys,
            );
        }

        $keysToTag = $this->affectedAttributeKeys;

        if (! $this->force && $keysToTag !== []) {
            $alreadyTagged = DesignAttribute::query()
                ->where('design_id', $design->id)
                ->where('taxonomy_version', $this->toVersion)
                ->where('source', AttributeSource::Ai->value)
                ->whereIn('attribute_key', $keysToTag)
                ->pluck('attribute_key')
                ->all();

            $keysToTag = array_values(array_diff($keysToTag, $alreadyTagged));
        }

        if ($keysToTag === []) {
            return;
        }

        $tagging->tag(
            design: $design,
            capture: $design->currentCapture,
            taxonomyVersion: $this->toVersion,
            onlyAttributeKeys: $keysToTag,
        );
    }
}
