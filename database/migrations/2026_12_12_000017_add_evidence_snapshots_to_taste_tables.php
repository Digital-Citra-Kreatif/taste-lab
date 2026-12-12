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
        Schema::table('taste_swipes', function (Blueprint $table): void {
            $table->string('kind', 32)->default('swipe')->after('generation_id');
            $table->unsignedBigInteger('evidence_sequence')->nullable()->after('kind');
            $table->string('selection_role', 16)->nullable()->after('evidence_sequence');
            $table->foreignUlid('capture_id')->nullable()->after('selection_role')->constrained('taste_design_captures')->nullOnDelete();
            $table->string('feature_space_hash', 64)->nullable()->after('capture_id');
            $table->binary('feature_vector')->nullable()->after('feature_space_hash');
            $table->unsignedBigInteger('revision_before')->default(0)->after('feature_vector');

            $table->index(['session_id', 'evidence_sequence'], 'taste_swipes_session_sequence_idx');
            $table->index(['session_id', 'kind'], 'taste_swipes_session_kind_idx');
        });

        Schema::table('taste_evaluation_sessions', function (Blueprint $table): void {
            $table->binary('initial_posterior')->nullable()->after('posterior');
            $table->unsignedBigInteger('evidence_revision')->default(0)->after('initial_posterior');
            $table->string('stop_reason', 32)->nullable()->after('evidence_revision');
        });

        Schema::table('taste_profiles', function (Blueprint $table): void {
            $table->unsignedBigInteger('evidence_revision')->nullable()->after('effective_weights');
            $table->boolean('draft_stale')->default(false)->after('evidence_revision');
            $table->json('claim_reviews')->nullable()->after('draft_stale');
        });

        // Legacy generation votes (round = -1, only possible on SQLite)
        // become kind=generation rows in the session's current round, and
        // every historical row gets a chronological evidence sequence
        // ordered by round/position/created_at. Plain PHP keeps this
        // portable across SQLite and strict MySQL.
        DB::table('taste_swipes')
            ->whereNotNull('generation_id')
            ->where('round', '<', 0)
            ->update(['kind' => 'generation', 'round' => 0]);

        $sequences = [];
        $rows = DB::table('taste_swipes')
            ->orderBy('session_id')
            ->orderBy('round')
            ->orderBy('position')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get(['id', 'session_id']);

        foreach ($rows as $row) {
            $sessionId = (string) $row->session_id;
            $sequences[$sessionId] = ($sequences[$sessionId] ?? 0) + 1;
            DB::table('taste_swipes')
                ->where('id', $row->id)
                ->update(['evidence_sequence' => $sequences[$sessionId]]);
        }

        // Altering these tables on SQLite rebuilds them and loses the
        // WHERE predicates of the partial unique indexes created by the
        // original migrations. Recreate them explicitly (MySQL keeps
        // its generated-column unique indexes untouched by ADD COLUMN).
        $driver = Schema::getConnection()->getDriverName();

        if (in_array($driver, ['sqlite', 'pgsql'], true)) {
            DB::statement('DROP INDEX IF EXISTS taste_swipes_session_design_active_unique');
            DB::statement(
                'CREATE UNIQUE INDEX taste_swipes_session_design_active_unique ON taste_swipes (session_id, design_id) WHERE undone_at IS NULL AND design_id IS NOT NULL'
            );
            DB::statement('DROP INDEX IF EXISTS taste_sessions_one_active_per_project');
            DB::statement(
                "CREATE UNIQUE INDEX taste_sessions_one_active_per_project ON taste_evaluation_sessions (project_id) WHERE status IN ('running', 'concluded')"
            );
        }
    }

    public function down(): void
    {
        Schema::table('taste_profiles', function (Blueprint $table): void {
            $table->dropColumn(['evidence_revision', 'draft_stale', 'claim_reviews']);
        });

        Schema::table('taste_evaluation_sessions', function (Blueprint $table): void {
            $table->dropColumn(['initial_posterior', 'evidence_revision', 'stop_reason']);
        });

        Schema::table('taste_swipes', function (Blueprint $table): void {
            $table->dropIndex('taste_swipes_session_sequence_idx');
            $table->dropIndex('taste_swipes_session_kind_idx');
            $table->dropForeign(['capture_id']);
            $table->dropColumn([
                'kind',
                'evidence_sequence',
                'selection_role',
                'capture_id',
                'feature_space_hash',
                'feature_vector',
                'revision_before',
            ]);
        });
    }
};
