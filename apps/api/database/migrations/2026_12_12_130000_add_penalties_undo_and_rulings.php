<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('match_squad_results', function (Blueprint $table): void {
            $table->decimal('points_override', 10, 4)->nullable();
            $table->string('penalty_reason', 160)->nullable();
        });
        Schema::table('intake_drafts', function (Blueprint $table): void {
            $table->json('undo')->nullable();
        });
        Schema::create('intake_rulings', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('event_id')->constrained('events')->cascadeOnDelete();
            $table->string('kind', 40);
            $table->boolean('active')->default(true);
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestampsTz();
            $table->unique(['event_id', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('intake_rulings');
        Schema::table('intake_drafts', function (Blueprint $table): void {
            $table->dropColumn('undo');
        });
        Schema::table('match_squad_results', function (Blueprint $table): void {
            $table->dropColumn(['points_override', 'penalty_reason']);
        });
    }
};
