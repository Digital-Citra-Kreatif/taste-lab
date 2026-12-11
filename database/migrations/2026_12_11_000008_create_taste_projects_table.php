<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('taste_projects', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('name');
            $table->string('client_name')->nullable();
            $table->text('brief')->nullable();
            $table->string('industry', 64)->nullable()->index();
            $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 32)->default('draft')->index();
            $table->ulid('active_session_id')->nullable()->index();
            $table->ulid('confirmed_profile_id')->nullable()->index();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('taste_projects');
    }
};
