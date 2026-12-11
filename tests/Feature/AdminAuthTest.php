<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;

function createUserWithRole(?string $role = null, string $password = 'StrongPass#2026!'): User
{
    $user = User::query()->create([
        'name' => 'Taste User',
        'email' => fake()->unique()->safeEmail(),
        'password' => Hash::make($password),
    ]);

    if ($role !== null) {
        $user->assignRole($role);
    }

    return $user;
}

it('redirects guests from admin routes to the login page', function () {
    $this->get('/admin')->assertRedirect('/admin/login');
    $this->get('/admin/taste/projects')->assertRedirect('/admin/login');
});

it('renders the sunrice admin login page', function () {
    $this->get('/admin/login')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Auth/Login', false));
});

it('allows a user with panel access to sign in and sign out', function () {
    $password = 'StrongPass#2026!';
    $user = createUserWithRole('admin', $password);

    $this->post('/admin/login', [
        'email' => $user->email,
        'password' => $password,
    ])->assertRedirect('/admin');

    $this->assertAuthenticatedAs($user);

    $this->get('/admin')->assertOk();

    $this->post('/admin/logout')->assertRedirect('/admin/login');

    $this->assertGuest();
});

it('rejects invalid login credentials', function () {
    $user = createUserWithRole('admin', 'StrongPass#2026!');

    $this->from('/admin/login')
        ->post('/admin/login', [
            'email' => $user->email,
            'password' => 'WrongPassword#999!',
        ])
        ->assertRedirect('/admin/login')
        ->assertSessionHasErrors('email');

    $this->assertGuest();
});

it('forbids signed-in users without panel access', function () {
    $user = createUserWithRole(null);

    $this->actingAs($user)
        ->get('/admin')
        ->assertForbidden();
});
