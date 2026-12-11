<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('taste_generations', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('project_id')->constrained('taste_projects')->cascadeOnDelete();
            $table->foreignUlid('profile_id')->nullable()->constrained('taste_profiles')->nullOnDelete();
            $table->string('kind', 32)->index();
            $table->ulid('parent_id')->nullable()->index();
            $table->string('status', 32)->default('pending')->index();
            $table->json('reference_ids')->nullable();
            $table->json('trait_map')->nullable();
            $table->json('output')->nullable();
            $table->string('html_path')->nullable();
            $table->json('screenshots')->nullable();
            $table->json('clone_check')->nullable();
            $table->string('tier', 32)->nullable();
            $table->string('model', 128)->nullable();
            $table->decimal('cost_usd', 10, 6)->nullable();
            $table->text('error')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('taste_generations');
    }
};
