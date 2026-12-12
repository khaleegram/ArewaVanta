<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('intake_drafts', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('event_id')->constrained('events')->cascadeOnDelete();
            $table->foreignUlid('match_id')->nullable()->constrained('matches')->nullOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('status', 16)->default('reading');
            $table->json('game')->nullable();
            $table->json('reading')->nullable();
            $table->json('decisions')->nullable();
            $table->json('draft')->nullable();
            $table->unsignedInteger('base_lock_version')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->text('error')->nullable();
            $table->timestampTz('published_at')->nullable();
            $table->timestampsTz();
            $table->index(['event_id', 'status']);
            $table->index(['match_id', 'status']);
        });
        Schema::create('intake_files', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('draft_id')->constrained('intake_drafts')->cascadeOnDelete();
            $table->string('disk', 40);
            $table->string('path');
            $table->string('name', 200);
            $table->string('mime', 40);
            $table->char('sha256', 64);
            $table->timestampsTz();
            $table->unique(['draft_id', 'sha256']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('intake_files');
        Schema::dropIfExists('intake_drafts');
    }
};
