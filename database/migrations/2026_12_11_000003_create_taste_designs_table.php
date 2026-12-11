<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('taste_designs', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('url', 512)->unique();
            $table->string('site_name')->nullable();
            $table->foreignUlid('source_id')->nullable()->constrained('taste_sources')->nullOnDelete();
            $table->string('source_kind', 32)->nullable()->index();
            $table->string('status', 32)->default('pending')->index();
            $table->ulid('duplicate_of_id')->nullable()->index();
            $table->ulid('current_capture_id')->nullable()->index();
            $table->text('description')->nullable();
            $table->string('headline_summary', 500)->nullable();
            $table->json('quality')->nullable();
            $table->string('industry', 64)->nullable()->index();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('taste_designs');
    }
};
