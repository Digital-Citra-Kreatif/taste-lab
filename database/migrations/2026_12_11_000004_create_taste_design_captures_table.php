<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('taste_design_captures', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('design_id')->constrained('taste_designs')->cascadeOnDelete();
            $table->timestamp('captured_at')->nullable()->index();
            $table->string('fold_path')->nullable();
            $table->string('full_path')->nullable();
            $table->string('mobile_path')->nullable();
            $table->string('thumb_path')->nullable();
            $table->string('blurhash')->nullable();
            $table->string('html_path')->nullable();
            $table->json('branding')->nullable();
            $table->json('measured')->nullable();
            $table->json('firecrawl_meta')->nullable();
            $table->boolean('full_truncated')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('taste_design_captures');
    }
};
