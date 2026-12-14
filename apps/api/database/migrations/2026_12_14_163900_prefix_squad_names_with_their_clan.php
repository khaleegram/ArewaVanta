<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Teams stand on their own now, so "Squad 3" alone is ambiguous. Give every team still carrying an automatic
 * name its former clan's name in front ("ALPHA FOUR Squad 3"). Owners can rename a team afterwards; renamed
 * teams are left alone and past results keep the name they were saved under.
 */
return new class extends Migration
{
    public function up(): void
    {
        $clans = DB::table('clans')->pluck('name', 'id');
        foreach (DB::table('squads')->get(['id', 'clan_id', 'name']) as $squad) {
            if (preg_match('/^Squad \d+$/', $squad->name) === 1 && isset($clans[$squad->clan_id])) {
                DB::table('squads')->where('id', $squad->id)->update(['name' => mb_substr($clans[$squad->clan_id].' '.$squad->name, 0, 120)]);
            }
        }
    }

    public function down(): void
    {
        foreach (DB::table('squads')->get(['id', 'clan_id', 'name']) as $squad) {
            if (preg_match('/ (Squad \d+)$/', $squad->name, $m) === 1) {
                DB::table('squads')->where('id', $squad->id)->update(['name' => $m[1]]);
            }
        }
    }
};
