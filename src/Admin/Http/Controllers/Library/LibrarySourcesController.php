<?php

declare(strict_types=1);

namespace TasteLab\Admin\Http\Controllers\Library;

use App\Enums\Taste\CrawlRunStatus;
use App\Enums\Taste\DesignStatus;
use App\Enums\Taste\SourceKind;
use App\Models\Taste\CrawlRun;
use App\Models\Taste\Design;
use App\Models\Taste\Source;
use App\Models\Taste\TaxonomyAttribute;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use TasteLab\Curation\Contracts\CurationActions;
use TasteLab\Library\Services\TaxonomyQueryService;
use TasteLab\Library\Support\DesignPresenter;

/**
 * Manages curation sources (`taste_sources`), crawl run history, and
 * single/bulk manual URL pasting (SPEC §6.2, §6.9).
 */
final class LibrarySourcesController
{
    public function index(Request $request, TaxonomyQueryService $taxonomy): Response
    {
        $sourceFilter = (string) $request->string('source_id');
        $statusFilter = (string) $request->string('run_status');

        $sources = Source::query()
            ->withCount([
                'designs',
                'designs as published_designs_count' => static fn (Builder $q) => $q->where('status', DesignStatus::Published->value),
                'crawlRuns',
            ])
            ->orderBy('name')
            ->get()
            ->map(static fn (Source $source): array => [
                'id' => $source->id,
                'name' => $source->name,
                'kind' => $source->kind->value,
                'config' => $source->config ?? [],
                'active' => $source->active,
                'last_crawled_at' => $source->last_crawled_at?->toIso8601String(),
                'designs_count' => (int) ($source->designs_count ?? 0),
                'published_designs_count' => (int) ($source->published_designs_count ?? 0),
                'crawl_runs_count' => (int) ($source->crawl_runs_count ?? 0),
                'created_at' => $source->created_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        $crawlRuns = CrawlRun::query()
            ->with('source')
            ->when($sourceFilter !== '', static fn (Builder $q) => $q->where('source_id', $sourceFilter))
            ->when(
                $statusFilter !== '' && CrawlRunStatus::tryFrom($statusFilter) !== null,
                static fn (Builder $q) => $q->where('status', $statusFilter),
            )
            ->orderByDesc('started_at')
            ->orderByDesc('created_at')
            ->paginate(15)
            ->withQueryString()
            ->through(static fn (CrawlRun $run): array => [
                'id' => $run->id,
                'source_id' => $run->source_id,
                'source_name' => $run->source !== null ? $run->source->name : 'Deleted source',
                'source_kind' => $run->source?->kind->value,
                'status' => $run->status->value,
                'stats' => $run->stats ?? [],
                'started_at' => $run->started_at?->toIso8601String(),
                'finished_at' => $run->finished_at?->toIso8601String(),
                'error' => $run->error,
                'created_at' => $run->created_at?->toIso8601String(),
            ]);

        /** @var TaxonomyAttribute|null $industryAttr */
        $industryAttr = TaxonomyAttribute::query()
            ->forVersion($taxonomy->currentVersion())
            ->where('key', 'industry')
            ->first();

        return Inertia::render('Taste/Library/Sources', [
            'sources' => $sources,
            'crawlRuns' => $crawlRuns,
            'filters' => [
                'source_id' => $sourceFilter,
                'run_status' => $statusFilter,
            ],
            'sourceKinds' => DesignPresenter::sourceKindOptions(),
            'crawlStatuses' => array_map(
                static fn (CrawlRunStatus $s): array => ['value' => $s->value, 'label' => ucfirst($s->value)],
                CrawlRunStatus::cases(),
            ),
            'industries' => $industryAttr !== null ? ($industryAttr->options ?? []) : [],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'kind' => ['required', 'string', Rule::enum(SourceKind::class)],
            'active' => ['sometimes', 'boolean'],
            'config' => ['nullable', 'array'],
        ]);

        Source::query()->create([
            'name' => trim((string) $validated['name']),
            'kind' => SourceKind::from((string) $validated['kind']),
            'active' => (bool) ($validated['active'] ?? true),
            'config' => $validated['config'] ?? [],
        ]);

        return back()->with('success', "Source '{$validated['name']}' created.");
    }

    public function update(Request $request, Source $source): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'kind' => ['required', 'string', Rule::enum(SourceKind::class)],
            'active' => ['sometimes', 'boolean'],
            'config' => ['nullable', 'array'],
        ]);

        $source->update([
            'name' => trim((string) $validated['name']),
            'kind' => SourceKind::from((string) $validated['kind']),
            'active' => (bool) ($validated['active'] ?? $source->active),
            'config' => $validated['config'] ?? $source->config ?? [],
        ]);

        return back()->with('success', "Source '{$source->name}' updated.");
    }

    public function destroy(Source $source): RedirectResponse
    {
        $name = $source->name;
        $source->delete();

        return back()->with('success', "Source '{$name}' deleted.");
    }

    public function crawl(Source $source, CurationActions $curation): RedirectResponse
    {
        $run = $curation->triggerSourceCrawl($source);

        if ($run !== null) {
            return back()->with('success', "Crawl run started for '{$source->name}'.");
        }

        return back()->with('success', "Crawl requested for '{$source->name}' (curation pipeline W6 will execute queued crawls).");
    }

    public function pasteManualUrls(Request $request, CurationActions $curation): RedirectResponse
    {
        $validated = $request->validate([
            'urls' => ['required', 'string', 'max:50000'],
            'source_id' => ['nullable', 'string', Rule::exists('taste_sources', 'id')],
            'industry' => ['nullable', 'string', 'max:64'],
        ]);

        $rawTokens = preg_split('/[\r\n,;\s]+/', (string) $validated['urls'], -1, PREG_SPLIT_NO_EMPTY);
        if ($rawTokens === false || $rawTokens === []) {
            return back()->withErrors(['urls' => 'Paste at least one valid http(s) URL.']);
        }

        $candidateUrls = [];
        $invalidCount = 0;

        foreach ($rawTokens as $token) {
            $trimmed = trim($token);
            if ($trimmed === '') {
                continue;
            }

            $normalized = Design::normalizeUrl($trimmed);
            $parts = parse_url($normalized);
            $scheme = is_array($parts) ? ($parts['scheme'] ?? null) : null;
            $host = is_array($parts) ? ($parts['host'] ?? null) : null;

            if (
                ! is_string($scheme)
                || ! in_array($scheme, ['http', 'https'], true)
                || ! is_string($host)
                || $host === ''
                || filter_var($normalized, FILTER_VALIDATE_URL) === false
            ) {
                $invalidCount++;

                continue;
            }

            $candidateUrls[$normalized] = $host;
        }

        if ($candidateUrls === []) {
            return back()->withErrors(['urls' => 'No valid http(s) URLs found in input.']);
        }

        $existingUrls = Design::withTrashed()
            ->whereIn('url', array_keys($candidateUrls))
            ->pluck('url')
            ->flip()
            ->all();

        $sourceId = isset($validated['source_id']) && $validated['source_id'] !== ''
            ? (string) $validated['source_id']
            : null;

        if ($sourceId === null) {
            $manualSource = Source::query()->firstOrCreate(
                ['kind' => SourceKind::Manual, 'name' => 'Manual URLs'],
                ['active' => true, 'config' => []],
            );
            $sourceId = $manualSource->id;
        }

        $industry = isset($validated['industry']) && $validated['industry'] !== ''
            ? (string) $validated['industry']
            : null;

        $createdIds = [];
        $duplicateCount = count($rawTokens) - $invalidCount - count($candidateUrls);

        DB::transaction(function () use ($candidateUrls, $existingUrls, $sourceId, $industry, &$createdIds, &$duplicateCount): void {
            foreach ($candidateUrls as $url => $host) {
                if (isset($existingUrls[$url])) {
                    $duplicateCount++;

                    continue;
                }

                $design = Design::query()->create([
                    'url' => $url,
                    'site_name' => $host,
                    'source_id' => $sourceId,
                    'source_kind' => SourceKind::Manual,
                    'status' => DesignStatus::Pending,
                    'industry' => $industry,
                ]);

                $createdIds[] = $design->id;
            }
        });

        if ($createdIds !== []) {
            $curation->enqueuePendingDesigns($createdIds);
        }

        $createdCount = count($createdIds);
        $message = "Added {$createdCount} pending design(s)";
        if ($duplicateCount > 0 || $invalidCount > 0) {
            $message .= " (skipped {$duplicateCount} duplicate(s), {$invalidCount} invalid URL(s))";
        }

        return back()->with('success', $message.'.');
    }
}
