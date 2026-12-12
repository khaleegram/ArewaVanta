<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Enums\RoleScope;
use App\Models\Clan;
use App\Models\EventSquad;
use App\Models\IntakeDraft;
use App\Models\MatchSquad;
use App\Models\MatchSquadResult;
use App\Models\Player;
use App\Models\RoleAssignment;
use App\Models\Squad;
use App\Models\User;
use Database\Seeders\ArewaVantaFoundationSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class IntakeWorkflowTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_screenshots_are_read_filed_to_the_next_empty_game_and_shown_on_the_board(): void
    {
        [$organizer, $eventId, $matchId] = $this->competition();
        $this->travelTo(now()->setDate(2026, 10, 31)->setTime(20, 0));
        $this->reader();

        $created = $this->actingAs($organizer, 'sanctum')->post("/api/v1/manage/events/{$eventId}/intake/drafts", ['images' => [UploadedFile::fake()->image('board.png', 1200, 800)]], ['Accept' => 'application/json'])->assertStatus(202);

        $draft = $this->actingAs($organizer, 'sanctum')->getJson('/api/v1/manage/intake/drafts/'.$created->json('data.id'))->assertOk()->json('data');
        $this->assertSame('ready', $draft['status']);
        $this->assertSame($matchId, $draft['match']['id']);
        $this->assertSame('inferred', $draft['game']['source']);
        $this->assertCount(3, $draft['draft']['rows']);

        $board = $this->actingAs($organizer, 'sanctum')->getJson("/api/v1/manage/events/{$eventId}/intake")->assertOk()->json('data');
        $this->assertContains($board['days'][0]['games'][0]['state'], ['ready', 'needs_you']);
    }

    public function test_edits_are_versioned_and_publishing_saves_results_and_creates_the_new_player(): void
    {
        [$organizer, $eventId, $matchId, $kano] = $this->competition();
        $this->reader();
        $id = $this->actingAs($organizer, 'sanctum')->post("/api/v1/manage/events/{$eventId}/intake/drafts", ['images' => [UploadedFile::fake()->image('board.png', 1200, 800)], 'match_id' => $matchId], ['Accept' => 'application/json'])->json('data.id');
        $draft = IntakeDraft::query()->findOrFail($id);

        $edited = $this->actingAs($organizer, 'sanctum')->patchJson("/api/v1/manage/intake/drafts/{$id}", ['version' => $draft->version, 'ops' => [['op' => 'row', 'key' => '12', 'team_kills' => 20]]])->assertOk()->json('data');
        $this->assertSame($draft->version + 1, $edited['version']);
        $this->assertSame(20, collect($edited['draft']['rows'])->firstWhere('slot', 12)['team_kills']);
        $this->actingAs($organizer, 'sanctum')->patchJson("/api/v1/manage/intake/drafts/{$id}", ['version' => $draft->version, 'ops' => [['op' => 'row', 'key' => '12', 'team_kills' => 5]]])->assertStatus(409);

        $result = $this->actingAs($organizer, 'sanctum')->postJson("/api/v1/manage/intake/drafts/{$id}/publish")->assertOk()->json('data');

        $this->assertSame(2, $result['result']['saved_teams']);
        $this->assertCount(1, $result['result']['held'], 'The slot with no squad is held, not lost.');
        $this->assertSame(1, $result['result']['created_players']);
        $this->assertDatabaseHas('players', ['current_ign' => 'Zelkova99']);
        $this->assertSame(2, MatchSquadResult::query()->count());
        $this->assertSame(20, (int) MatchSquadResult::query()->where('squad_id', $kano->id)->value('team_kills'));
        $this->actingAs($organizer, 'sanctum')->postJson("/api/v1/manage/intake/drafts/{$id}/publish")->assertStatus(409);
    }

    public function test_publishing_refuses_when_another_organizer_saved_the_game_in_the_meantime(): void
    {
        [$organizer, $eventId, $matchId] = $this->competition();
        $this->reader();
        $first = $this->actingAs($organizer, 'sanctum')->post("/api/v1/manage/events/{$eventId}/intake/drafts", ['images' => [UploadedFile::fake()->image('a.png', 1200, 800)], 'match_id' => $matchId], ['Accept' => 'application/json'])->json('data.id');
        $second = $this->actingAs($organizer, 'sanctum')->post("/api/v1/manage/events/{$eventId}/intake/drafts", ['images' => [UploadedFile::fake()->image('b.png', 1300, 800)], 'match_id' => $matchId], ['Accept' => 'application/json'])->json('data.id');

        $this->actingAs($organizer, 'sanctum')->postJson("/api/v1/manage/intake/drafts/{$first}/publish")->assertOk();
        $this->actingAs($organizer, 'sanctum')->postJson("/api/v1/manage/intake/drafts/{$second}/publish")->assertStatus(409);

        $draft = IntakeDraft::query()->findOrFail($second);
        $this->actingAs($organizer, 'sanctum')->patchJson("/api/v1/manage/intake/drafts/{$second}", ['version' => $draft->version, 'ops' => [['op' => 'rebase']]])->assertOk();
        $this->actingAs($organizer, 'sanctum')->postJson("/api/v1/manage/intake/drafts/{$second}/publish")->assertOk();
    }

    public function test_someone_without_access_cannot_open_a_draft(): void
    {
        [$organizer, $eventId] = $this->competition();
        $this->reader();
        $id = $this->actingAs($organizer, 'sanctum')->post("/api/v1/manage/events/{$eventId}/intake/drafts", ['images' => [UploadedFile::fake()->image('board.png', 1200, 800)]], ['Accept' => 'application/json'])->json('data.id');

        $this->actingAs(User::factory()->create(), 'sanctum')->getJson("/api/v1/manage/intake/drafts/{$id}")->assertForbidden();
    }

    private function reader(): void
    {
        Storage::fake('local');
        config(['services.deepseek.key' => 'test-key']);
        $reading = ['teams' => [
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
