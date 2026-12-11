<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('taste_taxonomy_attributes', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('key', 64);
            $table->unsignedInteger('version')->default(1);
            $table->string('group', 64)->index();
            $table->string('kind', 32)->index();
            $table->string('label');
            $table->json('options')->nullable();
            $table->json('scale')->nullable();
            $table->text('jev_instructions')->nullable();
            $table->json('jev_criteria')->nullable();
            $table->boolean('in_preference_model')->default(true);
            $table->boolean('core')->default(false);
            $table->unsignedInteger('sort')->default(0);
            $table->timestamps();

            $table->unique(['key', 'version'], 'taste_taxonomy_key_version_unique');
            $table->index(['version', 'sort'], 'taste_taxonomy_version_sort_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('taste_taxonomy_attributes');
    }
};
