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
use TasteLab\Admin\Http\Controllers\ProjectsController;
use TasteLab\Admin\Http\Controllers\ProjectSessionsController;
use TasteLab\Admin\Http\Controllers\SwipeController;
use TasteLab\Admin\Http\Controllers\TasteAiCallsController;
use TasteLab\Admin\Http\Controllers\TasteAiUsageController;
use TasteLab\Admin\Http\Controllers\TastePlaceholderController;
use TasteLab\Admin\Http\Controllers\TasteSettingsController;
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
                });

                Route::middleware('can:'.Permissions::PROJECTS_VIEW)->group(function (): void {
                    Route::get('projects', [ProjectsController::class, 'index'])->name('projects.index');
                    Route::get('projects/{project}', [ProjectsController::class, 'show'])->name('projects.show');
                    Route::get('projects/{project}/profile', [TastePlaceholderController::class, 'projectsProfile'])->name('projects.profile');
                    Route::get('projects/{project}/create', [TastePlaceholderController::class, 'projectsCreateRuns'])->name('projects.create-runs');
                });

                Route::middleware('can:'.Permissions::LIBRARY_VIEW)->group(function (): void {
                    Route::get('library', [TastePlaceholderController::class, 'libraryIndex'])->name('library.index');
                    Route::get('library/coverage', [TastePlaceholderController::class, 'libraryCoverage'])->name('library.coverage');
                    Route::get('library/designs/{design}', [TastePlaceholderController::class, 'libraryShow'])->name('library.show');
                });

                Route::middleware('can:'.Permissions::LIBRARY_MANAGE)->group(function (): void {
                    Route::get('library/review-queue', [TastePlaceholderController::class, 'libraryReviewQueue'])->name('library.review-queue');
                    Route::get('library/sources', [TastePlaceholderController::class, 'librarySources'])->name('library.sources');
                });

                Route::get('taxonomy', [TastePlaceholderController::class, 'taxonomyIndex'])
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
