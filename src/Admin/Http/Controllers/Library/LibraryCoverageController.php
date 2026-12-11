<?php

declare(strict_types=1);

namespace TasteLab\Admin\Http\Controllers\Library;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use TasteLab\Admin\Permissions;
use TasteLab\Curation\Contracts\CurationActions;
use TasteLab\Library\Jobs\ComputeCoveragePcaJob;
use TasteLab\Library\Services\CoveragePcaService;
use TasteLab\Library\Services\TaxonomyQueryService;

/**
 * Library coverage dashboard and 2-D embedding projection (SPEC §6.8).
 */
final class LibraryCoverageController
{
    public function index(
        Request $request,
        TaxonomyQueryService $taxonomy,
        CoveragePcaService $pcaService,
    ): Response {
        $version = $taxonomy->currentVersion();
        $coverage = $taxonomy->coverageReport($version);

        $pca = $pcaService->getCached();
        $pcaQueued = false;

        if ($pca === null) {
            ComputeCoveragePcaJob::dispatch(null, $version);
            $pca = $pcaService->getCached();
            $pcaQueued = $pca === null;
        }

        return Inertia::render('Taste/Library/Coverage', [
            'coverage' => $coverage,
            'pca' => $pca,
            'pcaQueued' => $pcaQueued,
            'canManage' => $request->user()?->can(Permissions::LIBRARY_MANAGE) ?? false,
        ]);
    }

    public function fillGap(Request $request, CurationActions $curation): RedirectResponse
    {
        $validated = $request->validate([
            'dimension' => ['required', 'string', 'max:64'],
            'option' => ['required', 'string', 'max:128'],
            'label' => ['nullable', 'string', 'max:255'],
        ]);

        $dimension = (string) $validated['dimension'];
        $option = (string) $validated['option'];
        $label = isset($validated['label']) ? (string) $validated['label'] : null;

        $run = $curation->fillCoverageGap($dimension, $option, $label);

        if ($run !== null) {
            return back()->with('success', "Search crawl started for {$dimension}: ".($label ?? $option).'.');
        }

        return back()->with('success', "Fill-gap request recorded for {$dimension}: ".($label ?? $option).' (curation pipeline W6 will execute queued searches).');
    }

    public function recomputePca(TaxonomyQueryService $taxonomy): RedirectResponse
    {
        ComputeCoveragePcaJob::dispatch(null, $taxonomy->currentVersion());

        return back()->with('success', '2-D PCA projection recomputation queued.');
    }
}
