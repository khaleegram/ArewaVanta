<?php

namespace Tests\Concerns;

use App\Enums\Role;
use App\Enums\RoleScope;
use App\Models\Clan;
use App\Models\EventSquad;
use App\Models\MatchSquad;
use App\Models\Player;
use App\Models\RoleAssignment;
use App\Models\Squad;
use App\Models\User;
use Database\Seeders\ArewaVantaFoundationSeeder;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

trait BuildsIntakeCompetition
{
    private function reader(?array $teams = null): void
    {
        Storage::fake('local');
        config(['services.deepseek.key' => 'test-key']);
        $reading = ['teams' => $teams ?? [
            ['team_label' => 'TEAM12', 'team_number' => 12, 'placement' => 1, 'players' => [['name' => 'GrBtness', 'kills' => 13], ['name' => 'Zelkova99', 'kills' => 4]]],
            ['team_label' => 'TEAM6', 'team_number' => 6, 'placement' => 2, 'players' => [['name' => 'SILKY', 'kills' => 7]]],
            ['team_label' => 'TEAM21', 'team_number' => 21, 'placement' => 3, 'players' => [['name' => 'Nobody', 'kills' => 2]]],
        ], 'warnings' => []];
        Http::fake(['https://api.deepseek.com/chat/completions' => Http::response(['choices' => [['message' => ['content' => json_encode($reading)], 'finish_reason' => 'stop']]])]);
    }

    /** @return array{User, string, string, Squad} */
    private function competition(): array
    {
        $this->travelTo(now()->setDate(2026, 10, 27)->setTime(10, 0));
        $this->seed(ArewaVantaFoundationSeeder::class);
        $organizer = User::factory()->create();
        RoleAssignment::factory()->for($organizer)->create(['role' => Role::Organizer->value, 'scope_type' => RoleScope::Global->value, 'scope_id' => '*']);
        $clanA = Clan::factory()->create(['name' => 'Kano Clan', 'tag' => 'KC']);
        $clanB = Clan::factory()->create(['name' => 'Sokoto Clan', 'tag' => 'SC']);
        $squadA = Squad::factory()->create(['clan_id' => $clanA->id, 'name' => 'Kano Reapers', 'squad_number' => 1, 'tag' => 'KR1']);
        $squadB = Squad::factory()->create(['clan_id' => $clanB->id, 'name' => 'Sokoto Storm', 'squad_number' => 1, 'tag' => 'SS1']);
        Player::factory()->create(['clan_id' => $clanA->id, 'current_ign' => 'GrBtness']);
        Player::factory()->create(['clan_id' => $clanB->id, 'current_ign' => 'SILKY']);
        $season = $this->actingAs($organizer, 'sanctum')->postJson('/api/v1/manage/seasons', ['name' => 'Intake Season'])->assertCreated()->json('data');
        $event = $this->actingAs($organizer, 'sanctum')->postJson('/api/v1/manage/events', ['title' => 'Intake Cup', 'season_id' => $season['id']])->assertCreated()->json('data');
        $matchId = $event['days'][0]['matches'][0]['id'];
        EventSquad::query()->create(['event_id' => $event['id'], 'squad_id' => $squadA->id, 'status' => 'active', 'slot_number' => 12]);
        EventSquad::query()->create(['event_id' => $event['id'], 'squad_id' => $squadB->id, 'status' => 'active', 'slot_number' => 6]);
        MatchSquad::query()->create(['match_id' => $matchId, 'squad_id' => $squadA->id, 'entry_status' => 'expected']);
        MatchSquad::query()->create(['match_id' => $matchId, 'squad_id' => $squadB->id, 'entry_status' => 'expected']);

        return [$organizer, $event['id'], $matchId, $squadA];
    }
}
