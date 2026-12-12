<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->boolean('is_demo')->default(false)->index();
            $table->timestamp('demo_expires_at')->nullable();
        });

        Schema::table('taste_designs', function (Blueprint $table): void {
            $table->string('provenance', 32)->nullable()->index();
        });

        Schema::table('taste_design_captures', function (Blueprint $table): void {
            $table->string('provenance', 32)->nullable()->index();
        });

        Schema::table('taste_projects', function (Blueprint $table): void {
            $table->string('provenance', 32)->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropIndex(['is_demo']);
            $table->dropColumn(['is_demo', 'demo_expires_at']);
        });

        Schema::table('taste_designs', function (Blueprint $table): void {
            $table->dropIndex(['provenance']);
            $table->dropColumn('provenance');
        });

        Schema::table('taste_design_captures', function (Blueprint $table): void {
            $table->dropIndex(['provenance']);
            $table->dropColumn('provenance');
        });

        Schema::table('taste_projects', function (Blueprint $table): void {
            $table->dropIndex(['provenance']);
            $table->dropColumn('provenance');
        });
    }
};
