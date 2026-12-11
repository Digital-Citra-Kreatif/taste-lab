<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('taste_ai_calls', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('task', 64)->index();
            $table->string('scope', 32)->default('other')->index();
            $table->string('tier', 32)->index();
            $table->string('provider', 64)->index();
            $table->string('model', 160)->index();
            $table->unsignedSmallInteger('attempt')->default(1);
            $table->boolean('success')->default(false)->index();
            $table->unsignedSmallInteger('status_code')->nullable();
            $table->string('error_class', 255)->nullable();
            $table->text('error_message')->nullable();
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->unsignedInteger('cached_tokens')->nullable();
            $table->decimal('cost_usd', 12, 8)->nullable();
            $table->unsignedInteger('latency_ms')->default(0);
            $table->string('related_type', 160)->nullable();
            $table->string('related_id', 64)->nullable();
            $table->string('project_id', 64)->nullable()->index();
            $table->boolean('uncalibrated')->default(false);
            $table->longText('prompt_body')->nullable();
            $table->longText('response_body')->nullable();
            $table->json('meta')->nullable();
            $table->timestamps();

            $table->index(['related_type', 'related_id']);
            $table->index('created_at');
            $table->index(['scope', 'created_at']);
            $table->index(['project_id', 'scope', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('taste_ai_calls');
    }
};
