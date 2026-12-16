<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('match_rooms', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('match_id')->unique()->constrained('matches')->cascadeOnDelete();
            $table->string('code', 64);
            $table->text('password')->nullable();
            $table->string('note', 160)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('notified_at')->nullable();
            $table->unsignedInteger('notified_count')->default(0);
            $table->timestamps();
        });
        // Anyone can turn on alerts, signed in or not. A signed-in device remembers whose it is.
        Schema::create('public_push_subscriptions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('endpoint_hash', 64)->unique();
            $table->text('endpoint');
            $table->string('public_key');
            $table->string('auth_token');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('public_push_subscriptions');
        Schema::dropIfExists('match_rooms');
    }
};
