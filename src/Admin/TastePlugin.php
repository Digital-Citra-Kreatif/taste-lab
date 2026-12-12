<?php

declare(strict_types=1);

namespace TasteLab\Admin;

use Illuminate\Support\Facades\Route;
use Sunrice\Admin\Assets\PluginBundle;
use Sunrice\Admin\BasePlugin;
use Sunrice\Admin\Navigation\NavigationItem;
use Sunrice\Admin\Panel;
use Sunrice\Admin\Resources\Forms\Form;
use Sunrice\Admin\Settings\SettingsFields;
use TasteLab\Admin\Http\Controllers\Library\LibraryCapturePreviewController;
use TasteLab\Admin\Http\Controllers\Library\LibraryCoverageController;
use TasteLab\Admin\Http\Controllers\Library\LibraryDesignsController;
use TasteLab\Admin\Http\Controllers\Library\LibraryReviewQueueController;
use TasteLab\Admin\Http\Controllers\Library\LibrarySourcesController;
use TasteLab\Admin\Http\Controllers\ProjectCreateController;
use TasteLab\Admin\Http\Controllers\ProjectProfilesController;
use TasteLab\Admin\Http\Controllers\ProjectsController;
use TasteLab\Admin\Http\Controllers\ProjectSessionsController;
use TasteLab\Admin\Http\Controllers\SwipeController;
use TasteLab\Admin\Http\Controllers\TasteAiCallsController;
use TasteLab\Admin\Http\Controllers\TasteAiUsageController;
use TasteLab\Admin\Http\Controllers\TasteSettingsController;
use TasteLab\Admin\Http\Controllers\TaxonomyController;
use TasteLab\Settings\TasteSettings;

/**
 * Registers Taste Lab's permissions, roles, navigation, placeholder pages
 * and admin frontend bundle with the Sunrice admin panel.
 */
final class TastePlugin extends BasePlugin
{
    public const string ID = 'taste';

    public function id(): string
    {
        return self::ID;
    }

    public function register(Panel $panel): void
    {
        // Shared Inertia prop driving the demo-mode badge in the admin UI.
        $panel->share('tasteFakeAi', static fn (): bool => (bool) config('taste.fake_ai', false));

        $panel->permissions(...Permissions::all());

        foreach (Permissions::defaultRoles() as $role => $permissions) {
            $panel->defaultRole($role, $permissions);
        }

        $panel->privilegedPermissions(
            Permissions::SETTINGS_MANAGE,
            Permissions::TAXONOMY_MANAGE,
        );

        $panel->navigation(
            NavigationItem::make('taste.projects')
                ->label('Projects')
                ->url('taste/projects')
                ->icon('folder')
                ->group('Taste Lab')
                ->sort(10)
                ->permission(Permissions::PROJECTS_VIEW),

            NavigationItem::make('taste.library')
                ->label('Library')
                ->url('taste/library')
                ->icon('library')
                ->group('Taste Lab')
                ->sort(20)
                ->permission(Permissions::LIBRARY_VIEW),
            NavigationItem::make('taste.library.designs')
                ->label('Designs')
                ->url('taste/library')
                ->icon('layout-grid')
                ->parent('taste.library')
                ->sort(10)
                ->permission(Permissions::LIBRARY_VIEW),
            NavigationItem::make('taste.library.coverage')
                ->label('Coverage')
                ->url('taste/library/coverage')
                ->icon('chart-column')
                ->parent('taste.library')
                ->sort(20)
                ->permission(Permissions::LIBRARY_VIEW),
            NavigationItem::make('taste.library.review-queue')
                ->label('Review queue')
                ->url('taste/library/review-queue')
                ->icon('inbox')
                ->parent('taste.library')
                ->sort(30)
                ->permission(Permissions::LIBRARY_MANAGE),
            NavigationItem::make('taste.library.sources')
                ->label('Sources & crawls')
                ->url('taste/library/sources')
                ->icon('globe')
                ->parent('taste.library')
                ->sort(40)
                ->permission(Permissions::LIBRARY_MANAGE),

            NavigationItem::make('taste.taxonomy')
                ->label('Taxonomy')
                ->url('taste/taxonomy')
                ->icon('tags')
                ->group('Taste Lab')
                ->sort(30)
                ->permission(Permissions::TAXONOMY_MANAGE),

            NavigationItem::make('taste.ai')
                ->label('AI')
                ->url('taste/ai/usage')
                ->icon('bot')
                ->group('Taste Lab')
                ->sort(40)
                ->permission(Permissions::SETTINGS_MANAGE),
            NavigationItem::make('taste.ai.usage')
                ->label('AI usage')
                ->url('taste/ai/usage')
                ->icon('chart-column')
                ->parent('taste.ai')
                ->sort(10)
                ->permission(Permissions::SETTINGS_MANAGE),
            NavigationItem::make('taste.ai.calls')
                ->label('AI call log')
                ->url('taste/ai/calls')
                ->icon('history')
                ->parent('taste.ai')
                ->sort(20)
                ->permission(Permissions::SETTINGS_MANAGE),
        );

        $panel->settingsPage(
            'taste',
            'Taste Lab',
            TasteSettingsController::class,
            Permissions::SETTINGS_MANAGE,
            fields: fn (): SettingsFields => SettingsFields::make(TasteSettings::class, TasteSettings::form(new Form)),
        );

        $panel->routes(function (): void {
            Route::prefix('taste')->name('taste.')->group(function (): void {
                // Register static "projects/create" before the "{project}" wildcard.
                Route::middleware('can:'.Permissions::PROJECTS_MANAGE)->group(function (): void {
                    Route::get('projects/create', [ProjectsController::class, 'create'])->name('projects.create');
                    Route::post('projects', [ProjectsController::class, 'store'])->name('projects.store');
                    Route::get('projects/{project}/edit', [ProjectsController::class, 'edit'])->name('projects.edit');
                    Route::put('projects/{project}', [ProjectsController::class, 'update'])->name('projects.update');
                    Route::patch('projects/{project}', [ProjectsController::class, 'update']);
                    Route::delete('projects/{project}', [ProjectsController::class, 'destroy'])->name('projects.destroy');
                    Route::post('projects/{project}/restore', [ProjectsController::class, 'restore'])
                        ->withTrashed()
                        ->name('projects.restore');
                    Route::post('projects/{project}/status', [ProjectsController::class, 'transitionStatus'])
                        ->name('projects.status');

                    Route::get('projects/{project}/evaluation', [ProjectSessionsController::class, 'index'])
                        ->name('projects.evaluation');
                    Route::post('projects/{project}/sessions/start', [ProjectSessionsController::class, 'start'])
                        ->name('projects.sessions.start');
                    Route::post('projects/{project}/sessions/reset', [ProjectSessionsController::class, 'reset'])
                        ->name('projects.sessions.reset');
                    Route::post('projects/{project}/sessions/{session}/restore', [ProjectSessionsController::class, 'restore'])
                        ->name('projects.sessions.restore');
                    Route::post('projects/{project}/sessions/{session}/conclude', [ProjectSessionsController::class, 'conclude'])
                        ->name('projects.sessions.conclude');
                    Route::post('projects/{project}/sessions/{session}/reopen', [ProjectSessionsController::class, 'reopen'])
                        ->name('projects.sessions.reopen');

                    Route::get('projects/{project}/swipe', [SwipeController::class, 'show'])
                        ->name('projects.swipe');

                    Route::get('sessions/{session}/next', [SwipeController::class, 'next'])
                        ->name('sessions.next');
                    Route::post('sessions/{session}/swipes', [SwipeController::class, 'storeSwipe'])
                        ->name('sessions.swipes.store');
                    Route::delete('sessions/{session}/swipes/last', [SwipeController::class, 'destroyLastSwipe'])
                        ->name('sessions.swipes.destroy-last');
                    Route::post('sessions/{session}/finish', [SwipeController::class, 'finish'])
                        ->name('sessions.finish');
                    Route::get('sessions/{session}/summary', [SwipeController::class, 'summary'])
                        ->name('sessions.summary');

                    Route::post('projects/{project}/profile/generate', [ProjectProfilesController::class, 'generate'])
                        ->name('projects.profile.generate');
                    Route::put('projects/{project}/profiles/{profile}/overrides', [ProjectProfilesController::class, 'upsertOverride'])
                        ->name('projects.profiles.overrides.upsert');
                    Route::delete('projects/{project}/profiles/{profile}/overrides/{feature}', [ProjectProfilesController::class, 'destroyOverride'])
                        ->name('projects.profiles.overrides.destroy');
                    Route::put('projects/{project}/profiles/{profile}/moodboard', [ProjectProfilesController::class, 'updateMoodboard'])
                        ->name('projects.profiles.moodboard');
                    Route::put('projects/{project}/profiles/{profile}/narrative', [ProjectProfilesController::class, 'updateNarrative'])
                        ->name('projects.profiles.narrative');
                    Route::put('projects/{project}/profiles/{profile}/notes', [ProjectProfilesController::class, 'updateNotes'])
                        ->name('projects.profiles.notes');
                    Route::put('projects/{project}/profiles/{profile}/claim-reviews', [ProjectProfilesController::class, 'markClaim'])
                        ->name('projects.profiles.claim-reviews');
                    Route::put('projects/{project}/profiles/{profile}/comment-corrections', [ProjectProfilesController::class, 'correctComment'])
                        ->name('projects.profiles.comment-corrections');
                    Route::post('projects/{project}/profiles/{profile}/regenerate', [ProjectProfilesController::class, 'regenerate'])
                        ->name('projects.profiles.regenerate');
                    Route::post('projects/{project}/profiles/{profile}/refine', [ProjectProfilesController::class, 'refine'])
                        ->name('projects.profiles.refine');
                    Route::post('projects/{project}/profiles/{profile}/confirm', [ProjectProfilesController::class, 'confirm'])
                        ->name('projects.profiles.confirm');
                    Route::post('projects/{project}/profiles/{profile}/branch', [ProjectProfilesController::class, 'branch'])
                        ->name('projects.profiles.branch');
                });

                Route::middleware('can:'.Permissions::PROJECTS_VIEW)->group(function (): void {
                    Route::get('projects', [ProjectsController::class, 'index'])->name('projects.index');
                    Route::get('projects/{project}', [ProjectsController::class, 'show'])->name('projects.show');
                    Route::get('projects/{project}/profile', [ProjectProfilesController::class, 'index'])->name('projects.profile');
                    Route::get('projects/{project}/profiles/{profile}', [ProjectProfilesController::class, 'show'])->name('projects.profiles.show');
                    Route::get('projects/{project}/create', [ProjectCreateController::class, 'index'])->name('projects.create-runs');
                    Route::get('projects/{project}/create/status', [ProjectCreateController::class, 'status'])->name('projects.create-runs.status');
                    Route::get('projects/{project}/create-runs/{run}/status', [ProjectCreateController::class, 'statusByRun'])->name('projects.create-runs.run-status');
                    Route::get('projects/{project}/generations/{generation}/screenshots/{variant}', [ProjectCreateController::class, 'screenshot'])
                        ->whereIn('variant', ['fold', 'full', 'mobile'])
                        ->name('projects.generations.screenshots.show');
                    Route::get('projects/{project}/generations/{generation}/image', [ProjectCreateController::class, 'image'])->name('projects.generations.image');
                    Route::get('projects/{project}/generations/{generation}/html', [ProjectCreateController::class, 'html'])->name('projects.generations.html');
                    Route::get('projects/{project}/generations/{generation}/tokens.json', [ProjectCreateController::class, 'tokensJson'])->name('projects.generations.tokens.json');
                    Route::get('projects/{project}/generations/{generation}/tokens.css', [ProjectCreateController::class, 'tokensCss'])->name('projects.generations.tokens.css');
                    Route::get('projects/{project}/generations/{generation}/brief.md', [ProjectCreateController::class, 'briefMarkdown'])->name('projects.generations.brief.md');
                    Route::get('projects/{project}/generations/{generation}/export.zip', [ProjectCreateController::class, 'exportZip'])->name('projects.generations.export.zip');
                });

                Route::middleware('can:'.Permissions::CREATE_RUN)->group(function (): void {
                    Route::post('projects/{project}/create-runs', [ProjectCreateController::class, 'store'])
                        ->name('projects.create-runs.store');
                    Route::post('projects/{project}/generations/{generation}/vote', [ProjectCreateController::class, 'vote'])
                        ->name('projects.generations.vote');
                    Route::post('projects/{project}/generations/{generation}/clone-review', [ProjectCreateController::class, 'cloneReview'])
                        ->name('projects.generations.clone-review');
                });

                Route::middleware('can:'.Permissions::LIBRARY_VIEW)->group(function (): void {
                    Route::get('library', [LibraryDesignsController::class, 'index'])->name('library.index');
                    Route::get('library/coverage', [LibraryCoverageController::class, 'index'])->name('library.coverage');
                    Route::get('library/designs-search', [LibraryDesignsController::class, 'search'])->name('library.search');
                    Route::get('library/designs/{design}', [LibraryDesignsController::class, 'show'])->name('library.show');
                    Route::get('library/captures/{capture}/{variant}', [LibraryCapturePreviewController::class, 'show'])
                        ->whereIn('variant', ['fold', 'full', 'mobile', 'thumb'])
                        ->name('library.captures.show');
                });

                Route::middleware('can:'.Permissions::LIBRARY_MANAGE)->group(function (): void {
                    Route::post('library/bulk-status', [LibraryDesignsController::class, 'bulkStatus'])->name('library.bulk-status');
                    Route::post('library/bulk-rerun', [LibraryDesignsController::class, 'bulkRerun'])->name('library.bulk-rerun');
                    Route::put('library/designs/{design}/status', [LibraryDesignsController::class, 'updateStatus'])->name('library.designs.status');
                    Route::put('library/designs/{design}/overrides', [LibraryDesignsController::class, 'upsertOverride'])->name('library.designs.overrides.upsert');
                    Route::delete('library/designs/{design}/overrides/{attributeKey}', [LibraryDesignsController::class, 'destroyOverride'])->name('library.designs.overrides.destroy');
                    Route::post('library/designs/{design}/rerun', [LibraryDesignsController::class, 'rerun'])->name('library.designs.rerun');

                    Route::get('library/review-queue', [LibraryReviewQueueController::class, 'index'])->name('library.review-queue');
                    Route::post('library/review-queue/{design}/decide', [LibraryReviewQueueController::class, 'decide'])->name('library.review-queue.decide');

                    Route::get('library/sources', [LibrarySourcesController::class, 'index'])->name('library.sources');
                    Route::post('library/sources', [LibrarySourcesController::class, 'store'])->name('library.sources.store');
                    Route::put('library/sources/{source}', [LibrarySourcesController::class, 'update'])->name('library.sources.update');
                    Route::delete('library/sources/{source}', [LibrarySourcesController::class, 'destroy'])->name('library.sources.destroy');
                    Route::post('library/sources/{source}/crawl', [LibrarySourcesController::class, 'crawl'])->name('library.sources.crawl');
                    Route::post('library/manual-urls', [LibrarySourcesController::class, 'pasteManualUrls'])->name('library.manual-urls');

                    Route::post('library/coverage/fill-gap', [LibraryCoverageController::class, 'fillGap'])->name('library.coverage.fill-gap');
                    Route::post('library/coverage/recompute-pca', [LibraryCoverageController::class, 'recomputePca'])->name('library.coverage.recompute-pca');
                });

                Route::get('taxonomy', [TaxonomyController::class, 'index'])
                    ->middleware('can:'.Permissions::TAXONOMY_MANAGE)
                    ->name('taxonomy.index');

                Route::middleware('can:'.Permissions::SETTINGS_MANAGE)->prefix('ai')->name('ai.')->group(function (): void {
                    Route::get('usage', TasteAiUsageController::class)->name('usage');
                    Route::get('calls', [TasteAiCallsController::class, 'index'])->name('calls');
                    Route::get('calls/{aiCall}', [TasteAiCallsController::class, 'show'])->name('calls.show');
                });
            });
        });

        $panel->bundle(
            PluginBundle::make(self::ID)
                ->named('Taste Lab')
                ->publishedFrom(base_path('resources/dist'), public_path('vendor/taste'))
                ->module('admin.js')
                ->style('admin.css')
                ->pages('Taste/'),
        );
    }
}
