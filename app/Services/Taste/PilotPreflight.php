<?php

declare(strict_types=1);

namespace App\Services\Taste;

use App\Models\Taste\Design;
use App\Models\Taste\DesignCapture;
use App\Models\Taste\Project;
use App\Models\User;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

/**
 * Guards the demo-to-pilot handoff: a real pilot database (demo mode off,
 * TASTE_FAKE_AI=false) must never contain demo-provenance rows or demo
 * accounts. Demo seeding normally targets its own database/disk/cache;
 * this preflight catches legacy or misconfigured demo data before a pilot
 * starts trusting it.
 */
final class PilotPreflight
{
    public const string PROVENANCE_DEMO = 'demo';

    public static function demoEnabled(): bool
    {
        return (bool) config('taste.demo.enabled', false)
            || (bool) config('taste.fake_ai', false);
    }

    public function isApplicable(): bool
    {
        return ! self::demoEnabled();
    }

    /**
     * Count demo-provenance rows and demo accounts, including legacy
     * markers written before the provenance columns existed (demo-seed
     * notes, example.test URLs, capture firecrawl_meta demo flags).
     *
     * Returns all-zero counts when the schema is not migrated yet (boot
     * before `php artisan migrate` must not crash).
     *
     * @return array{demo_users: int, demo_designs: int, demo_captures: int, demo_projects: int}
     */
    public function violations(): array
    {
        $none = ['demo_users' => 0, 'demo_designs' => 0, 'demo_captures' => 0, 'demo_projects' => 0];

        try {
            if (! Schema::hasTable('users') || ! Schema::hasTable('taste_designs')) {
                return $none;
            }

            $demoEmail = (string) config('taste.demo.admin_email', 'admin@taste-lab.local');
            $usersHaveDemoFlag = Schema::hasColumn('users', 'is_demo');
            $designsHaveProvenance = Schema::hasColumn('taste_designs', 'provenance');

            $demoUsers = ($usersHaveDemoFlag
                ? User::query()->where('is_demo', true)->count()
                : 0)
                + User::query()
                    ->where('email', $demoEmail)
                    ->when($usersHaveDemoFlag, static fn ($query) => $query->where('is_demo', false))
                    ->count();

            $demoDesigns = ($designsHaveProvenance
                ? Design::query()->where('provenance', self::PROVENANCE_DEMO)->count()
                : 0)
                + Design::query()
                    ->where(static function ($query): void {
                        $query->where('notes', 'like', 'demo-seed:%')
                            ->orWhere('url', 'like', '%example.test%');
                    })
                    ->when($designsHaveProvenance, static fn ($query) => $query->whereNull('provenance'))
                    ->count();

            $demoCaptures = 0;

            if (Schema::hasTable('taste_design_captures')) {
                $capturesHaveProvenance = Schema::hasColumn('taste_design_captures', 'provenance');

                $demoCaptures = ($capturesHaveProvenance
                    ? DesignCapture::query()->where('provenance', self::PROVENANCE_DEMO)->count()
                    : 0)
                    + DesignCapture::query()
                        ->where('firecrawl_meta->demo', true)
                        ->when($capturesHaveProvenance, static fn ($query) => $query->whereNull('provenance'))
                        ->count();
            }

            $demoProjects = 0;

            if (Schema::hasTable('taste_projects')) {
                $projectsHaveProvenance = Schema::hasColumn('taste_projects', 'provenance');

                $demoProjects = ($projectsHaveProvenance
                    ? Project::query()->where('provenance', self::PROVENANCE_DEMO)->count()
                    : 0)
                    + Project::query()
                        ->where('client_name', 'Demo client')
                        ->when($projectsHaveProvenance, static fn ($query) => $query->whereNull('provenance'))
                        ->count();
            }

            return [
                'demo_users' => $demoUsers,
                'demo_designs' => $demoDesigns,
                'demo_captures' => $demoCaptures,
                'demo_projects' => $demoProjects,
            ];
        } catch (Throwable) {
            return $none;
        }
    }

    public function hasViolations(): bool
    {
        return array_sum($this->violations()) > 0;
    }

    /**
     * @throws RuntimeException when demo data is present in a pilot database
     */
    public function assertCleanForPilot(): void
    {
        $violations = $this->violations();
        $total = array_sum($violations);

        if ($total === 0) {
            return;
        }

        $detail = collect($violations)
            ->filter(static fn (int $count): bool => $count > 0)
            ->map(static fn (int $count, string $key): string => "{$key}: {$count}")
            ->implode(', ');

        throw new RuntimeException(sprintf(
            'Pilot preflight refused to start: this database contains demo data (%s). '
            .'Start the pilot from a clean database import (see docs/pilot.md); demo rows '
            .'must never be mixed into a real pilot library.',
            $detail,
        ));
    }

    /**
     * Whether the boot-time preflight should enforce inside a console run.
     * Infrastructure commands (migrate, the preflight itself, ...) must stay
     * runnable so an operator can fix the database; queue workers and web
     * requests are enforced.
     */
    public function shouldEnforceAtBoot(): bool
    {
        if (! $this->isApplicable()) {
            return false;
        }

        if (! app()->runningInConsole()) {
            return true;
        }

        $argv = $_SERVER['argv'] ?? [];
        $skip = [
            'taste:pilot:preflight',
            'migrate',
            'migrate:fresh',
            'migrate:refresh',
            'migrate:rollback',
            'migrate:reset',
            'db:wipe',
            'db:seed',
            'key:generate',
        ];

        foreach ($argv as $arg) {
            if (is_string($arg) && in_array($arg, $skip, true)) {
                return false;
            }
        }

        return true;
    }
}
