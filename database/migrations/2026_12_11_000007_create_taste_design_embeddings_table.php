<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('taste_design_embeddings', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('design_id')->constrained('taste_designs')->cascadeOnDelete();
            $table->foreignUlid('capture_id')->nullable()->constrained('taste_design_captures')->nullOnDelete();
            $table->string('kind', 16);
            $table->string('model', 128);
            $table->unsignedInteger('dims');
            $table->binary('vector');
            $table->timestamps();

            $table->unique(['design_id', 'kind', 'model'], 'taste_design_embeddings_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('taste_design_embeddings');
    }
};
