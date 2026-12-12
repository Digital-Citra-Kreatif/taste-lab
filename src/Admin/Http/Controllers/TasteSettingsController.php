<?php

declare(strict_types=1);

namespace TasteLab\Admin\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Sunrice\Admin\Actions\Settings\SaveSettings;
use Sunrice\Admin\Panel;
use Sunrice\Admin\Resources\Forms\Form;
use Sunrice\Admin\Settings\SettingsFields;
use TasteLab\Ai\Config\AiProfile;
use TasteLab\Settings\TasteSettings;

/**
 * Taste Lab Settings page: DB-backed AI tier, Decisions, Embeddings, logging and budget overrides.
 */
final class TasteSettingsController
{
    public function edit(Request $request, Panel $panel): Response
    {
        $user = $request->user();
        $fields = SettingsFields::make(TasteSettings::class, TasteSettings::form(new Form))->props();
        $defaults = TasteSettings::configDefaults();

        $values = $fields['values'];
        foreach ($defaults as $key => $default) {
            if (($values[$key] ?? null) === null) {
                $values[$key] = $default;
            }
        }

        return Inertia::render('Taste/Settings/Edit', [
            'title' => 'Taste Lab settings',
            'description' => TasteSettings::description(),
            'settingsNav' => $user !== null ? $panel->settingsNavigation($user) : [],
            'form' => $fields['sections'],
            'values' => $values,
            'secrets' => $fields['secrets'],
            'aiProfile' => AiProfile::name(),
            'emberOnly' => AiProfile::isEmberOnly(),
        ]);
    }

    public function update(Request $request, SaveSettings $save): RedirectResponse
    {
        $fields = SettingsFields::make(TasteSettings::class, TasteSettings::form(new Form));
        $validated = $fields->validate($request->all());

        $save->handle(new TasteSettings, $validated);

        return back()->with('success', 'Taste Lab settings saved.');
    }
}
