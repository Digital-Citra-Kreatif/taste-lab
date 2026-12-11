<?php

declare(strict_types=1);

use App\Models\Taste\Project;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use TasteLab\Admin\Permissions;

function makeRoleUser(string $role): User
{
    $user = User::query()->create([
        'name' => ucfirst($role),
        'email' => fake()->unique()->safeEmail(),
        'password' => 'StrongPass#2026!',
    ]);
    $user->assignRole($role);

    return $user;
}

dataset('placeholder_pages', [
    'projects index' => ['/admin/taste/projects', 'Taste/Projects/Index'],
    'projects create' => ['/admin/taste/projects/create', 'Taste/Projects/Create'],
    'project swipe' => ['/admin/taste/projects/demo/swipe', 'Taste/Projects/Swipe'],
    'project profile' => ['/admin/taste/projects/demo/profile', 'Taste/Projects/Profile'],
    'project create runs' => ['/admin/taste/projects/demo/create', 'Taste/Projects/CreateRuns'],
    'library index' => ['/admin/taste/library', 'Taste/Library/Index'],
    'library detail' => ['/admin/taste/library/designs/demo', 'Taste/Library/Show'],
    'library coverage' => ['/admin/taste/library/coverage', 'Taste/Library/Coverage'],
    'library review queue' => ['/admin/taste/library/review-queue', 'Taste/Library/ReviewQueue'],
    'library sources' => ['/admin/taste/library/sources', 'Taste/Library/Sources'],
    'taxonomy' => ['/admin/taste/taxonomy', 'Taste/Taxonomy/Index'],
    'ai usage' => ['/admin/taste/ai/usage', 'Taste/Ai/Usage'],
    'ai call log' => ['/admin/taste/ai/calls', 'Taste/Ai/Calls'],
    'taste settings' => ['/admin/settings/taste', 'Taste/Settings/Edit'],
]);

it('returns 200 and renders the placeholder component for an admin', function (string $url, string $component) {
    $admin = makeRoleUser('admin');

    $this->actingAs($admin)
        ->get($url)
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component($component, false));
})->with('placeholder_pages');

it('enforces designer permissions across placeholder pages', function () {
    $designer = makeRoleUser('designer');
    $project = Project::factory()->create(['owner_id' => $designer->id]);

    $allowed = [
        '/admin/taste/projects',
        '/admin/taste/projects/create',
        "/admin/taste/projects/{$project->id}",
        "/admin/taste/projects/{$project->id}/evaluation",
        '/admin/taste/projects/demo/swipe',
        '/admin/taste/projects/demo/profile',
        '/admin/taste/projects/demo/create',
        '/admin/taste/library',
        '/admin/taste/library/designs/demo',
        '/admin/taste/library/coverage',
    ];

    foreach ($allowed as $url) {
        $this->actingAs($designer)->get($url)->assertOk();
    }

    $forbidden = [
        '/admin/taste/library/review-queue',
        '/admin/taste/library/sources',
        '/admin/taste/taxonomy',
        '/admin/taste/ai/usage',
        '/admin/taste/ai/calls',
        '/admin/settings/taste',
    ];

    foreach ($forbidden as $url) {
        $this->actingAs($designer)->get($url)->assertForbidden();
    }
});

it('enforces viewer permissions across placeholder pages', function () {
    $viewer = makeRoleUser('viewer');
    $project = Project::factory()->create();

    $allowed = [
        '/admin/taste/projects',
        "/admin/taste/projects/{$project->id}",
        '/admin/taste/projects/demo/profile',
        '/admin/taste/projects/demo/create',
    ];

    foreach ($allowed as $url) {
        $this->actingAs($viewer)->get($url)->assertOk();
    }

    $forbidden = [
        '/admin/taste/projects/create',
        "/admin/taste/projects/{$project->id}/evaluation",
        '/admin/taste/projects/demo/swipe',
        '/admin/taste/library',
        '/admin/taste/library/designs/demo',
        '/admin/taste/library/coverage',
        '/admin/taste/library/review-queue',
        '/admin/taste/library/sources',
        '/admin/taste/taxonomy',
        '/admin/taste/ai/usage',
        '/admin/taste/ai/calls',
        '/admin/settings/taste',
    ];

    foreach ($forbidden as $url) {
        $this->actingAs($viewer)->get($url)->assertForbidden();
    }
});

it('seeds admin, designer, and viewer roles with expected taste permissions', function () {
    $admin = Role::findByName('admin', 'web');
    $designer = Role::findByName('designer', 'web');
    $viewer = Role::findByName('viewer', 'web');

    expect($admin->hasPermissionTo(Permissions::LIBRARY_MANAGE))->toBeTrue()
        ->and($admin->hasPermissionTo(Permissions::TAXONOMY_MANAGE))->toBeTrue()
        ->and($admin->hasPermissionTo(Permissions::SETTINGS_MANAGE))->toBeTrue()
        ->and($admin->hasPermissionTo(Permissions::CREATE_RUN))->toBeTrue();

    expect($designer->hasPermissionTo(Permissions::PROJECTS_MANAGE))->toBeTrue()
        ->and($designer->hasPermissionTo(Permissions::PROJECTS_VIEW))->toBeTrue()
        ->and($designer->hasPermissionTo(Permissions::CREATE_RUN))->toBeTrue()
        ->and($designer->hasPermissionTo(Permissions::LIBRARY_VIEW))->toBeTrue()
        ->and($designer->hasPermissionTo(Permissions::LIBRARY_MANAGE))->toBeFalse()
        ->and($designer->hasPermissionTo(Permissions::SETTINGS_MANAGE))->toBeFalse();

    expect($viewer->hasPermissionTo(Permissions::PROJECTS_VIEW))->toBeTrue()
        ->and($viewer->hasPermissionTo(Permissions::PROJECTS_MANAGE))->toBeFalse()
        ->and($viewer->hasPermissionTo(Permissions::CREATE_RUN))->toBeFalse()
        ->and($viewer->hasPermissionTo(Permissions::LIBRARY_VIEW))->toBeFalse();
});
