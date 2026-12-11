<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('taste_design_attributes', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('design_id')->constrained('taste_designs')->cascadeOnDelete();
            $table->foreignUlid('capture_id')->nullable()->constrained('taste_design_captures')->nullOnDelete();
            $table->string('attribute_key', 64);
            $table->unsignedInteger('taxonomy_version')->default(1);
            $table->string('source', 32);
            $table->json('distribution')->nullable();
            $table->string('value', 128)->nullable();
            $table->float('confidence')->nullable();
            $table->string('model', 128)->nullable();
            $table->timestamps();

            $table->unique(
                ['design_id', 'attribute_key', 'taxonomy_version', 'source'],
                'taste_design_attrs_unique',
            );
            $table->index(['attribute_key', 'value'], 'taste_design_attrs_key_val_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('taste_design_attributes');
    }
};
