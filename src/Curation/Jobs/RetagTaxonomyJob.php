<?php

declare(strict_types=1);

namespace TasteLab\Curation\Jobs;

use App\Enums\Taste\DesignStatus;
use App\Models\Taste\Design;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use TasteLab\Curation\Services\TaggingService;

/**
 * Orchestrates re-tagging only affected attributes across all captured designs
 * when taxonomy_version changes (SPEC §6.3).
 */
final class RetagTaxonomyJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 2;

    /**
     * @param  list<string>|null  $explicitAttributeKeys
     */
    public function __construct(
        public readonly ?int $fromVersion = null,
        public readonly ?int $toVersion = null,
        public readonly ?array $explicitAttributeKeys = null,
        public readonly ?string $designId = null,
        public readonly bool $force = false,
        public readonly bool $sync = false,
    ) {}

    public function handle(TaggingService $tagging): void
    {
        $toVersion = $this->toVersion ?? TaggingService::currentTaxonomyVersion();
        $fromVersion = $this->fromVersion ?? max(1, $toVersion - 1);

        $affectedKeys = $this->explicitAttributeKeys !== null && $this->explicitAttributeKeys !== []
            ? $this->explicitAttributeKeys
            : $tagging->affectedAttributes($fromVersion, $toVersion);

        $query = Design::query()
            ->whereNotNull('current_capture_id')
            ->whereNotIn('status', [DesignStatus::Duplicate->value, DesignStatus::Rejected->value]);

        if ($this->designId !== null) {
            $query->where('id', $this->designId);
        }

        foreach ($query->cursor() as $design) {
            $job = new RetagDesignJob(
                designId: $design->id,
                fromVersion: $fromVersion,
                toVersion: $toVersion,
                affectedAttributeKeys: $affectedKeys,
                force: $this->force,
            );

            if ($this->sync) {
                dispatch_sync($job);
            } else {
                dispatch($job);
            }
        }
    }
}
