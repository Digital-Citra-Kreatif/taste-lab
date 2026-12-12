<?php

declare(strict_types=1);

use App\Enums\Taste\DesignStatus;
use App\Models\Taste\Design;
use App\Models\Taste\DesignAttribute;
use App\Models\Taste\DesignCapture;
use App\Models\Taste\DesignEmbedding;
use App\Models\Taste\Project;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    // Demo seeding requires demo mode (its own database/disk/cache).
    config(['taste.demo.enabled' => true]);
});

it('seeds a swipeable demo library, admin user and project without paid AI', function (): void {
    Storage::fake('taste');

    $this->artisan('taste:demo:seed', [
        '--designs' => 25,
        '--skip-real-captures' => true,
        '--admin-email' => 'demo-admin@example.test',
        '--admin-password' => 'Demo-secret-123!',
    ])->assertSuccessful();

    $designs = Design::query()->get();

    // Regression: generated compositions must be distinct per design, or
    // the quality-gate embedding dedupe (cosine >= 0.97) marks repeats
    // as duplicates and fewer than the target reach `published`.
    expect($designs)->toHaveCount(25)
        ->and($designs->where('status', DesignStatus::Published))->toHaveCount(25)
        ->and($designs->every(static fn (Design $d): bool => $d->description !== null && $d->current_capture_id !== null))
        ->toBeTrue();

    foreach ($designs as $design) {
        expect(DesignAttribute::query()->where('design_id', $design->id)->count())
            ->toBeGreaterThanOrEqual(40)
            ->and(DesignEmbedding::query()->where('design_id', $design->id)->count())
            ->toBe(2);

        $capture = $design->currentCapture;
        expect($capture)->not->toBeNull()
            ->and(Storage::disk('taste')->exists((string) $capture->fold_path))->toBeTrue()
            ->and(Storage::disk('taste')->exists((string) $capture->full_path))->toBeTrue();

        $bytes = (string) Storage::disk('taste')->get((string) $capture->fold_path);
        expect($bytes)->toStartWith("\x89PNG");
    }

    $admin = User::query()->where('email', 'demo-admin@example.test')->first();

    expect($admin)->not->toBeNull()
        ->and($admin->hasRole('admin'))->toBeTrue()
        // Random expiring demo password: the supplied --admin-password is ignored.
        ->and($admin->is_demo)->toBeTrue()
        ->and($admin->demo_expires_at)->not->toBeNull()
        ->and($admin->demo_expires_at->isFuture())->toBeTrue()
        ->and(Hash::check('Demo-secret-123!', $admin->password))->toBeFalse()
        ->and(Hash::check('Demo-admin-123!', $admin->password))->toBeFalse();

    // Demo provenance is marked on every seeded row.
    expect($designs->every(static fn (Design $d): bool => $d->provenance === 'demo'))->toBeTrue()
        ->and(DesignCapture::query()->where('provenance', 'demo')->count())->toBe(25)
        ->and(Project::query()->where('name', 'Demo Pilot Project')->first()?->provenance)->toBe('demo');
});

it('refuses to seed demo credentials in production without --force', function (): void {
    app()->detectEnvironment(static fn (): string => 'production');

    $this->artisan('taste:demo:seed', ['--designs' => 14])
        ->assertExitCode(1);
});
