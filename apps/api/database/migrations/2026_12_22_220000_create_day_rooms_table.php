<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('day_rooms', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('event_day_id')->unique()->constrained('event_days')->cascadeOnDelete();
            $table->string('code', 64);
            $table->text('password')->nullable();
            $table->string('note', 160)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('notified_at')->nullable();
            $table->unsignedInteger('notified_count')->default(0);
            $table->timestamps();
        });

        // Keep one existing room code per day, preferring the most recently updated match room.
        $existing = DB::table('match_rooms as room')
            ->join('matches as m', 'm.id', '=', 'room.match_id')
            ->orderByDesc('room.updated_at')
            ->orderByDesc('room.id')
            ->get([
                'm.event_day_id', 'room.code', 'room.password', 'room.note',
                'room.created_by', 'room.notified_at', 'room.notified_count',
                'room.created_at', 'room.updated_at',
            ]);
        $seenDays = [];
        foreach ($existing as $room) {
            if (isset($seenDays[$room->event_day_id])) {
                continue;
            }
            $seenDays[$room->event_day_id] = true;
            DB::table('day_rooms')->insert([
                'id' => (string) Str::ulid(),
                'event_day_id' => $room->event_day_id,
                'code' => $room->code,
                'password' => $room->password,
                'note' => $room->note,
                'created_by' => $room->created_by,
                'notified_at' => $room->notified_at,
                'notified_count' => $room->notified_count,
                'created_at' => $room->created_at,
                'updated_at' => $room->updated_at,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('day_rooms');
    }
};
