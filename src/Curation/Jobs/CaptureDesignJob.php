<?php

declare(strict_types=1);

namespace TasteLab\Curation\Jobs;

use App\Enums\Taste\DesignStatus;
use App\Models\Taste\Design;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use TasteLab\Ai\Jobs\Middleware\EnforceAiBudget;
use TasteLab\Ai\Models\AiCall;
use TasteLab\Curation\Exceptions\InsufficientFirecrawlCreditsException;
use TasteLab\Curation\Exceptions\PublishedCapReachedException;
use TasteLab\Curation\Services\CaptureService;
use Throwable;

/**
 * Captures run on their own queue (`captures`) behind a single worker with a
 * per-minute rate limit, so Firecrawl is never hit concurrently. A capture
 * that fails twice is permanently failed (failed_jobs + capture_failed_at
 * marker) and is not retried again automatically.
 */
final class CaptureDesignJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 2;

    /** Firecrawl scrapes (120s timeout + retries + downloads) exceed defaults. */
    public int $timeout = 300;

    public function __construct(
        public readonly string $designId,
        public readonly bool $force = false,
    ) {
        $this->onQueue((string) config('taste.curation.capture_queue', 'captures'));
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [60];
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [
            new EnforceAiBudget(AiCall::SCOPE_CURATION),
            new RateLimited('firecrawl-captures'),
        ];
    }

    public function handle(CaptureService $captures): void
    {
        $design = Design::query()->find($this->designId);
        if (! $design instanceof Design) {
            return;
        }

        // Permanently failed captures are not retried automatically; an
        // explicit forced re-capture is the only way back in.
        if (! $this->force
            && $design->capture_failed_at !== null
            && $design->current_capture_id === null) {
            return;
        }

        try {
            // Stop starting new captures once the published cap is reached.
            // Designs that already have a fresh capture are unaffected (the
            // capture call below is a no-op for them).
            $cap = (int) config('taste.curation.published_cap', 300);
            if ($cap > 0
                && ! $captures->hasFreshCapture($design)
                && Design::query()->where('status', DesignStatus::Published->value)->count() >= $cap) {
                throw new PublishedCapReachedException(
                    "Published cap of {$cap} reached; new captures stopped."
                );
            }

            $captures->capture($design, $this->force);
        } catch (PublishedCapReachedException|InsufficientFirecrawlCreditsException $e) {
            // Run-level stop conditions fail terminally in queue mode (no
            // retry/backoff burn) and abort the chain; sync callers get the
            // exception so they can stop their run explicitly.
            if ($this->job === null || $this->job instanceof SyncJob) {
                throw $e;
            }

            $this->fail($e);
        }
    }

    /**
     * Called after the final failed attempt. Marks the design capture-failed
     * (unless it already has a capture, or the stop was a run-level cap /
     * credit-floor condition rather than a per-design failure).
     */
    public function failed(Throwable $exception): void
    {
        if ($exception instanceof PublishedCapReachedException
            || $exception instanceof InsufficientFirecrawlCreditsException) {
            Log::warning('Capture stopped for this run: '.$exception->getMessage(), [
                'design_id' => $this->designId,
            ]);

            return;
        }

        $design = Design::query()->find($this->designId);
        if ($design instanceof Design && $design->current_capture_id === null) {
            $design->forceFill(['capture_failed_at' => now()])->save();
        }
    }
}
