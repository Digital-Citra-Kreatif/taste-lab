<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('taste_budget_reservations', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('scope', 32)->index();
            $table->string('project_id', 64)->nullable()->index();
            $table->decimal('estimated_usd', 12, 8);
            $table->decimal('actual_usd', 12, 8)->nullable();
            $table->string('state', 32)->default('pending')->index();
            $table->ulid('ai_call_id')->nullable();
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamps();

            $table->index(['scope', 'state', 'project_id']);
        });

        Schema::create('taste_budget_pauses', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('scope', 32)->nullable()->index();
            $table->string('project_id', 64)->nullable()->index();
            $table->string('job_class', 255);
            $table->longText('payload');
            $table->timestamp('retry_at')->index();
            $table->string('state', 32)->default('paused')->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('taste_budget_reservations');
        Schema::dropIfExists('taste_budget_pauses');
    }
};
