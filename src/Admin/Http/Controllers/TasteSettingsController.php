<?php

declare(strict_types=1);

namespace TasteLab\Admin\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Sunrice\Admin\Panel;

/**
 * Placeholder controller for Taste Lab's Settings section (SPEC §13).
 * W5/W9 will replace this with DB-backed tier, budget, evaluation and quality settings.
 */
final class TasteSettingsController
{
    public function edit(Request $request, Panel $panel): Response
    {
        $user = $request->user();

        return Inertia::render('Taste/Settings/Edit', [
            'title' => 'Taste Lab settings',
            'description' => 'Model tiers, budgets, evaluation defaults and quality thresholds.',
            'settingsNav' => $user !== null ? $panel->settingsNavigation($user) : [],
            'defaults' => [
                'budgets' => config('taste.budgets'),
                'evaluation' => config('taste.evaluation'),
                'quality_thresholds' => config('taste.curation.quality_thresholds'),
            ],
        ]);
    }

    public function update(): RedirectResponse
    {
        return back()->with('info', 'Taste Lab settings editing will be wired in a later workstream.');
    }
}
