<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('taste_designs', function (Blueprint $table): void {
            // Set when a capture has permanently failed (job tries exhausted).
            // Such designs are not automatically re-dispatched for capture;
            // a forced re-capture clears the marker on success.
            $table->timestamp('capture_failed_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('taste_designs', function (Blueprint $table): void {
            $table->dropIndex(['capture_failed_at']);
            $table->dropColumn('capture_failed_at');
        });
    }
};
