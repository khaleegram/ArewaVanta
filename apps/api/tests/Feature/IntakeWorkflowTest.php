<?php

namespace Tests\Feature;

use App\Models\IntakeDraft;
use App\Models\MatchSquadResult;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\Concerns\BuildsIntakeCompetition;
use Tests\TestCase;

final class IntakeWorkflowTest extends TestCase
{
    use BuildsIntakeCompetition;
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
}
