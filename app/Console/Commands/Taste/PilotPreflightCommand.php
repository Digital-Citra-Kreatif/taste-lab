<?php

declare(strict_types=1);

namespace App\Console\Commands\Taste;

use App\Services\Taste\PilotPreflight;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * Pilot preflight: refuses (non-zero exit) when demo-provenance rows or
 * demo accounts exist in the real pilot database. Also enforced at boot
 * when demo mode is off (see AppServiceProvider).
 */
final class PilotPreflightCommand extends Command
{
    protected $signature = 'taste:pilot:preflight';

    protected $description = 'Verify the pilot database contains no demo-seeded rows or demo accounts.';

    public function handle(PilotPreflight $preflight): int
    {
        if (PilotPreflight::demoEnabled()) {
            $this->error('Demo mode is enabled (TASTE_DEMO_MODE or TASTE_FAKE_AI). Pilot preflight applies to the real pilot database; re-run with demo mode off against the pilot database.');

            return self::FAILURE;
        }

        if (! Schema::hasTable('users') || ! Schema::hasTable('taste_designs')) {
            $this->error('Pilot database is not migrated yet (users/taste_designs tables missing). Run php artisan migrate first.');

            return self::FAILURE;
        }

        $violations = $preflight->violations();
        $total = array_sum($violations);

        if ($total > 0) {
            $this->error('Pilot preflight FAILED: demo data found in the pilot database:');
            foreach ($violations as $key => $count) {
                if ($count > 0) {
                    $this->line("  {$key}: {$count}");
                }
            }
            $this->line('Start the pilot from a clean database import (see docs/pilot.md). Demo rows must never be mixed into a real pilot library.');

            return self::FAILURE;
        }

        $this->info('Pilot preflight passed: no demo-provenance rows or demo accounts in this database.');

        return self::SUCCESS;
    }
}
