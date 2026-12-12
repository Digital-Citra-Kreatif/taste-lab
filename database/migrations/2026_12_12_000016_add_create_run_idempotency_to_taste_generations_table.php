<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('taste_generations', function (Blueprint $table): void {
            $table->string('idempotency_key', 191)->nullable()->unique();
            $table->unsignedBigInteger('created_by')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('taste_generations', function (Blueprint $table): void {
            $table->dropUnique(['idempotency_key']);
            $table->dropIndex(['created_by']);
            $table->dropColumn(['idempotency_key', 'created_by']);
        });
    }
};
