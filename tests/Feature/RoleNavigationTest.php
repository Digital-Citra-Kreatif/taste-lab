<?php

declare(strict_types=1);

use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;
use Sunrice\Admin\Panel;

/**
 * @param  list<array{group: string|null, items: list<array{key: string, children?: list<array{key: string}>}>}>  $groups
 * @return list<string>
 */
function flattenNavKeys(array $groups): array
{
    $keys = [];
    foreach ($groups as $group) {
        foreach ($group['items'] as $item) {
            $keys[] = $item['key'];
            foreach ($item['children'] ?? [] as $child) {
                $keys[] = $child['key'];
            }
        }
    }

    return $keys;
}

function userForRole(string $role): User
{
    $user = User::query()->create([
        'name' => ucfirst($role).' User',
        'email' => "{$role}@example.test",
        'password' => 'StrongPass#2026!',
    ]);
    $user->assignRole($role);

    return $user;
}

it('shows all taste lab and admin navigation entries to admin', function () {
    $admin = userForRole('admin');
    $navKeys = [];

    $this->actingAs($admin)
        ->get('/admin')
        ->assertOk()
        ->assertInertia(function (Assert $page) use (&$navKeys): void {
            /** @var list<array{group: string|null, items: list<array{key: string, children?: list<array{key: string}>}>}> $navigation */
            $navigation = $page->toArray()['props']['navigation'];
            $navKeys = flattenNavKeys($navigation);
        });

    expect($navKeys)->toContain(
        'taste.projects',
        'taste.library',
        'taste.library.designs',
        'taste.library.coverage',
        'taste.library.review-queue',
        'taste.library.sources',
        'taste.taxonomy',
        'taste.ai',
        'taste.ai.usage',
        'taste.ai.calls',
        'settings',
    );

    $settingsKeys = array_column(app(Panel::class)->settingsNavigation($admin), 'key');
    expect($settingsKeys)->toContain('taste');
});

it('shows projects and read-only library entries only to designer', function () {
    $designer = userForRole('designer');
    $navKeys = [];

    $this->actingAs($designer)
        ->get('/admin')
        ->assertOk()
        ->assertInertia(function (Assert $page) use (&$navKeys): void {
            /** @var list<array{group: string|null, items: list<array{key: string, children?: list<array{key: string}>}>}> $navigation */
            $navigation = $page->toArray()['props']['navigation'];
            $navKeys = flattenNavKeys($navigation);
        });

    expect($navKeys)->toContain(
        'taste.projects',
        'taste.library',
        'taste.library.designs',
        'taste.library.coverage',
    )->not->toContain(
        'taste.library.review-queue',
        'taste.library.sources',
        'taste.taxonomy',
        'taste.ai',
        'taste.ai.usage',
        'taste.ai.calls',
        'settings',
    );

    $settingsKeys = array_column(app(Panel::class)->settingsNavigation($designer), 'key');
    expect($settingsKeys)->not->toContain('taste');
});

it('shows only projects to viewer', function () {
    $viewer = userForRole('viewer');
    $navKeys = [];

    $this->actingAs($viewer)
        ->get('/admin')
        ->assertOk()
        ->assertInertia(function (Assert $page) use (&$navKeys): void {
            /** @var list<array{group: string|null, items: list<array{key: string, children?: list<array{key: string}>}>}> $navigation */
            $navigation = $page->toArray()['props']['navigation'];
            $navKeys = flattenNavKeys($navigation);
        });

    expect($navKeys)->toContain('taste.projects')
        ->not->toContain(
            'taste.library',
            'taste.library.designs',
            'taste.library.coverage',
            'taste.library.review-queue',
            'taste.library.sources',
            'taste.taxonomy',
            'taste.ai',
            'taste.ai.usage',
            'taste.ai.calls',
            'settings',
        );

    $settingsKeys = array_column(app(Panel::class)->settingsNavigation($viewer), 'key');
    expect($settingsKeys)->not->toContain('taste');
});
