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
        Schema::create('taste_swipes', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('session_id')->constrained('taste_evaluation_sessions')->cascadeOnDelete();
            $table->foreignUlid('design_id')->nullable()->constrained('taste_designs')->nullOnDelete();
            $table->foreignUlid('generation_id')->nullable()->constrained('taste_generations')->nullOnDelete();
            $table->unsignedInteger('round')->default(0);
            $table->unsignedInteger('position')->default(0);
            $table->string('verdict', 32);
            $table->json('chips')->nullable();
            $table->text('comment')->nullable();
            $table->json('parsed_signals')->nullable();
            $table->unsignedInteger('dwell_ms')->nullable();
            $table->boolean('expanded')->default(false);
            $table->boolean('viewed_mobile')->default(false);
            $table->float('predicted_p')->nullable();
            $table->binary('posterior_before')->nullable();
            $table->timestamp('undone_at')->nullable()->index();
            $table->timestamps();

            $table->index(['session_id', 'round', 'position'], 'taste_swipes_session_round_pos_idx');
        });

        $driver = Schema::getConnection()->getDriverName();

        if (in_array($driver, ['sqlite', 'pgsql'], true)) {
            DB::statement(
                'CREATE UNIQUE INDEX taste_swipes_session_design_active_unique ON taste_swipes (session_id, design_id) WHERE undone_at IS NULL AND design_id IS NOT NULL'
            );
        } elseif (in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::statement(
                "ALTER TABLE taste_swipes ADD COLUMN active_design_swipe_key VARCHAR(64) GENERATED ALWAYS AS (CASE WHEN undone_at IS NULL AND design_id IS NOT NULL THEN CONCAT(session_id, ':', design_id) ELSE NULL END) VIRTUAL, ADD UNIQUE INDEX taste_swipes_session_design_active_unique (active_design_swipe_key)"
            );
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('taste_swipes');
    }
};
