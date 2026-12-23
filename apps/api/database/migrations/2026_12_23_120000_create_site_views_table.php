<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_views', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('path', 512);
            $table->string('visitor_id', 64)->index();
            $table->string('referrer_host', 255)->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('device', 16)->default('desktop')->index();
            $table->string('browser', 32)->nullable();
            $table->string('os', 32)->nullable();
            $table->string('country', 2)->nullable();
            $table->timestampTz('viewed_at')->index();
            $table->timestamps();
            $table->index(['path', 'viewed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_views');
    }
};
