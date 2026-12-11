<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('taste_sources', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('name');
            $table->string('kind', 32)->index();
            $table->json('config')->nullable();
            $table->boolean('active')->default(true)->index();
            $table->timestamp('last_crawled_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('taste_sources');
    }
};
