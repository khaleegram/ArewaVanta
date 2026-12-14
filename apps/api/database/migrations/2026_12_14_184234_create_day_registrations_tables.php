<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('event_days', function (Blueprint $table): void {
            $table->timestampTz('registration_closes_at')->nullable();
        });
        Schema::create('day_registrations', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('event_day_id')->constrained('event_days')->cascadeOnDelete();
            $table->foreignUlid('squad_id')->constrained('squads')->cascadeOnDelete();
            $table->unsignedSmallInteger('slot_number');
            $table->foreignId('registered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['event_day_id', 'squad_id']);
            $table->unique(['event_day_id', 'slot_number']);
        });
        Schema::create('day_registration_players', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('day_registration_id')->constrained('day_registrations')->cascadeOnDelete();
            $table->foreignUlid('event_day_id')->constrained('event_days')->cascadeOnDelete();
            $table->foreignUlid('player_id')->constrained('players')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['day_registration_id', 'player_id']);
            $table->unique(['event_day_id', 'player_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('day_registration_players');
        Schema::dropIfExists('day_registrations');
        Schema::table('event_days', function (Blueprint $table): void {
            $table->dropColumn('registration_closes_at');
        });
    }
};
