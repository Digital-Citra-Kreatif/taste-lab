<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\Taste\PilotPreflight;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;

it('refuses to seed outside demo mode', function (): void {
    Storage::fake('taste');
    config(['taste.demo.enabled' => false, 'taste.fake_ai' => false]);

    $this->artisan('taste:demo:seed', [
        '--designs' => 12,
        '--skip-real-captures' => true,
        '--admin-email' => 'outside-demo@example.test',
    ])->assertExitCode(1);

    expect(User::query()->where('email', 'outside-demo@example.test')->exists())->toBeFalse();
});

it('never touches an existing account', function (): void {
    Storage::fake('taste');
    config(['taste.demo.enabled' => true]);

    $existing = User::query()->create([
        'name' => 'Real Person',
        'email' => 'demo-admin@example.test',
        'password' => 'Real-secret-123!',
    ]);

    $this->artisan('taste:demo:seed', [
        '--designs' => 12,
        '--skip-real-captures' => true,
        '--admin-email' => 'demo-admin@example.test',
        '--admin-password' => 'Overwrite-attempt-123!',
    ])->assertExitCode(1);

    $existing->refresh();

    expect(Hash::check('Real-secret-123!', $existing->password))->toBeTrue()
        ->and(Hash::check('Overwrite-attempt-123!', $existing->password))->toBeFalse()
        ->and($existing->hasRole('admin'))->toBeFalse()
        ->and($existing->is_demo)->toBeFalse();
});

it('generates a different random password per demo seed and prints it once', function (): void {
    Storage::fake('taste');
    config(['taste.demo.enabled' => true]);

    $passwords = [];

    foreach (['first@example.test', 'second@example.test'] as $email) {
        $exit = Artisan::call('taste:demo:seed', [
            '--designs' => 12,
            '--skip-real-captures' => true,
            '--admin-email' => $email,
            '--project-name' => 'Demo Pilot Project',
        ]);

        $output = Artisan::output();
        preg_match('/Password:\s+(\S+)/', $output, $m);
        $passwords[] = $m[1] ?? '';

        expect($exit)->toBe(0)
            ->and($m[1] ?? '')->not->toBe('')
            ->and($m[1] ?? '')->not->toBe('Demo-admin-123!');

        $user = User::query()->where('email', $email)->first();
        expect($user)->not->toBeNull()
            ->and(Hash::check($m[1], $user->password))->toBeTrue();
    }

    expect($passwords[0])->not->toBe($passwords[1]);
});

it('pilot preflight passes on a clean database and rejects demo data', function (): void {
    Storage::fake('taste');

    config(['taste.demo.enabled' => false, 'taste.fake_ai' => false]);

    $this->artisan('taste:pilot:preflight')->assertSuccessful();

    config(['taste.demo.enabled' => true]);

    $this->artisan('taste:demo:seed', [
        '--designs' => 12,
        '--skip-real-captures' => true,
        '--admin-email' => 'preflight-admin@example.test',
    ])->assertSuccessful();

    config(['taste.demo.enabled' => false, 'taste.fake_ai' => false]);

    $preflight = app(PilotPreflight::class);

    expect($preflight->hasViolations())->toBeTrue()
        ->and($preflight->violations()['demo_users'])->toBe(1)
        ->and($preflight->violations()['demo_designs'])->toBe(12);

    $this->artisan('taste:pilot:preflight')->assertExitCode(1);
});

it('logs out expired demo accounts', function (): void {
    $user = User::query()->create([
        'name' => 'Expired Demo',
        'email' => 'expired-demo@example.test',
        'password' => 'Expired-secret-123!',
    ]);
    $user->forceFill([
        'is_demo' => true,
        'demo_expires_at' => now()->subHour(),
    ])->save();

    expect($user->isExpiredDemoAccount())->toBeTrue();

    $this->actingAs($user)->get('/')->assertRedirectContains('/admin/login');

    expect(auth()->check())->toBeFalse();
});
