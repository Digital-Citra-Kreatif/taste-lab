<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('taste_profiles', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('project_id')->constrained('taste_projects')->cascadeOnDelete();
            $table->foreignUlid('session_id')->constrained('taste_evaluation_sessions')->cascadeOnDelete();
            $table->unsignedInteger('version')->default(1);
            $table->string('status', 32)->default('draft')->index();
            $table->json('export')->nullable();
            $table->json('writer_output')->nullable();
            $table->text('narrative_md')->nullable();
            $table->boolean('narrative_edited')->default(false);
            $table->json('overrides')->nullable();
            $table->json('effective_weights')->nullable();
            $table->json('pinned_design_ids')->nullable();
            $table->json('excluded_design_ids')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamps();

            $table->unique(['project_id', 'version'], 'taste_profiles_project_version_unique');
            $table->index(['project_id', 'status'], 'taste_profiles_project_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('taste_profiles');
    }
};
