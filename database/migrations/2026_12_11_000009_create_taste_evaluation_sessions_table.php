<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('taste_evaluation_sessions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('project_id')->constrained('taste_projects')->cascadeOnDelete();
            $table->string('swiper_type')->nullable();
            $table->string('swiper_id', 64)->nullable();
            $table->string('status', 32)->default('running')->index();
            $table->string('start_mode', 32)->default('blank');
            $table->ulid('start_from_profile_id')->nullable()->index();
            $table->unsignedInteger('taxonomy_version')->default(1);
            $table->string('feature_space_hash', 64)->nullable();
            $table->bigInteger('seed')->nullable();
            $table->json('posterior')->nullable();
            $table->unsignedInteger('round')->default(0);
            $table->json('round_queue')->nullable();
            $table->json('convergence')->nullable();
            $table->json('flags')->nullable();
            $table->json('settings')->nullable();
            $table->timestamp('concluded_at')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->foreignId('archived_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('archived_reason')->nullable();
            $table->timestamps();

            $table->index(['swiper_type', 'swiper_id'], 'taste_sessions_swiper_idx');
            $table->index(['project_id', 'status'], 'taste_sessions_project_status_idx');
        });

        $driver = Schema::getConnection()->getDriverName();

        if (in_array($driver, ['sqlite', 'pgsql'], true)) {
            DB::statement(
                "CREATE UNIQUE INDEX taste_sessions_one_active_per_project ON taste_evaluation_sessions (project_id) WHERE status IN ('running', 'concluded')"
            );
        } elseif (in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::statement(
                "ALTER TABLE taste_evaluation_sessions ADD COLUMN active_project_id CHAR(26) GENERATED ALWAYS AS (CASE WHEN status IN ('running', 'concluded') THEN project_id ELSE NULL END) VIRTUAL, ADD UNIQUE INDEX taste_sessions_one_active_per_project (active_project_id)"
            );
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('taste_evaluation_sessions');
    }
};
