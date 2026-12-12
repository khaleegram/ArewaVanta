<?php

namespace Tests\Feature;

use App\Models\IntakeDraft;
use App\Models\MatchSquadResult;
use App\Models\Player;
use App\Models\PlayerAlias;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsIntakeCompetition;
use Tests\TestCase;

final class IntakePhaseThreeTest extends TestCase
{
    use BuildsIntakeCompetition;
    use LazilyRefreshDatabase;

    public function test_a_saved_review_can_be_undone_until_someone_edits_the_game(): void
    {
        [$organizer, $eventId, $matchId, $kano] = $this->competition();
        $this->reader();
        $id = $this->upload($organizer, $eventId, $matchId);

        $this->actingAs($organizer, 'sanctum')->postJson("/api/v1/manage/intake/drafts/{$id}/publish")->assertOk();
        $this->assertDatabaseHas('players', ['current_ign' => 'Zelkova99']);
        $shown = $this->actingAs($organizer, 'sanctum')->getJson("/api/v1/manage/intake/drafts/{$id}")->json('data');
        $this->assertTrue($shown['can_undo']);

        $this->actingAs($organizer, 'sanctum')->postJson("/api/v1/manage/intake/drafts/{$id}/undo")->assertOk()->assertJsonPath('data.status', 'undone');
        $this->assertSame(0, MatchSquadResult::query()->whereNotNull('placement')->count());
        $this->assertDatabaseMissing('players', ['current_ign' => 'Zelkova99']);

        $second = $this->upload($organizer, $eventId, $matchId, 1300);
        $this->actingAs($organizer, 'sanctum')->postJson("/api/v1/manage/intake/drafts/{$second}/publish")->assertOk();
        $this->actingAs($organizer, 'sanctum')->postJson("/api/v1/manage/intake/drafts/{$id}/undo")->assertStatus(409);
        $this->assertSame(17, (int) MatchSquadResult::query()->where('squad_id', $kano->id)->value('team_kills'));
    }

    public function test_the_standings_impact_is_a_dry_run_that_saves_nothing(): void
    {
        [$organizer, $eventId, $matchId] = $this->competition();
        $this->reader();
        $id = $this->upload($organizer, $eventId, $matchId);

        $impact = $this->actingAs($organizer, 'sanctum')->getJson("/api/v1/manage/intake/drafts/{$id}/impact")->assertOk()->json('data');

        $this->assertNotNull($impact);
        $this->assertCount(2, $impact['rows']);
        $this->assertSame(1, collect($impact['rows'])->min('after_rank'));
        $this->assertSame(0, MatchSquadResult::query()->count());
        $this->assertDatabaseMissing('players', ['current_ign' => 'Zelkova99']);
    }

    public function test_the_wrong_slot_rule_scores_zero_and_follows_into_the_standings(): void
    {
        [$organizer, $eventId, $matchId, $kano] = $this->competition();
        $this->reader([
            ['team_label' => 'TEAM12', 'team_number' => 12, 'placement' => 1, 'players' => [['name' => 'SILKY', 'kills' => 9]]],
            ['team_label' => 'TEAM6', 'team_number' => 6, 'placement' => 2, 'players' => [['name' => 'Zorro', 'kills' => 3], ['name' => 'Quentin', 'kills' => 1]]],
        ]);
        $id = $this->upload($organizer, $eventId, $matchId);
        $draft = IntakeDraft::query()->findOrFail($id);
        $row = collect($draft->draft['rows'])->firstWhere('slot', 12);
        $this->assertSame('out_of_slot', $row['status']);
        $this->assertNull($row['penalty']);

        $this->actingAs($organizer, 'sanctum')->patchJson("/api/v1/manage/intake/drafts/{$id}", ['version' => $draft->version, 'ops' => [['op' => 'ruling', 'kind' => 'wrong_slot_zero', 'active' => true]]])
            ->assertOk()->assertJsonPath('data.rule_wrong_slot_zero', true);
        $this->actingAs($organizer, 'sanctum')->postJson("/api/v1/manage/intake/drafts/{$id}/publish")->assertOk();

        $saved = MatchSquadResult::query()->where('squad_id', $kano->id)->firstOrFail();
        $this->assertSame('0.0000', (string) $saved->total_points);
        $this->assertSame(9, (int) $saved->team_kills, 'The kills are kept; only the points are zero.');
        $this->assertSame('Played out of its slot', $saved->penalty_reason);
    }

    public function test_the_command_bar_turns_a_sentence_into_checked_edits(): void
    {
        [$organizer, $eventId, $matchId] = $this->competition();
        $reading = ['teams' => [['team_label' => 'TEAM12', 'team_number' => 12, 'placement' => 1, 'players' => [['name' => 'GrBtness', 'kills' => 13]]]], 'warnings' => []];
        $reply = fn (array $content) => ['choices' => [['message' => ['content' => json_encode($content)], 'finish_reason' => 'stop']]];
        Storage::fake('local');
        config(['services.deepseek.key' => 'test-key']);
        Http::fake(['https://api.deepseek.com/chat/completions' => Http::sequence()
            ->push($reply($reading))
            ->push($reply(['reply' => 'Set slot 12 to 30 kills.', 'commands' => [['op' => 'row', 'slot' => 12, 'team_kills' => 30], ['op' => 'row', 'slot' => 99, 'team_kills' => 5]]]))
            ->push($reply(['reply' => 'Set slot 12 to 30 kills.', 'commands' => [['op' => 'row', 'slot' => 12, 'team_kills' => 30]]]))]);
        $id = $this->upload($organizer, $eventId, $matchId);
        $draft = IntakeDraft::query()->findOrFail($id);

        $bad = $this->actingAs($organizer, 'sanctum')->postJson("/api/v1/manage/intake/drafts/{$id}/command", ['version' => $draft->version, 'text' => 'slot 12 had 30 kills'])->assertOk();
        $this->assertSame(0, $bad->json('applied'), 'One bad command rejects the whole sentence rather than half-applying it.');
        $this->assertStringContainsString('slot 99', $bad->json('reply'));

        $ok = $this->actingAs($organizer, 'sanctum')->postJson("/api/v1/manage/intake/drafts/{$id}/command", ['version' => $draft->version, 'text' => 'slot 12 had 30 kills'])->assertOk();
        $this->assertSame(1, $ok->json('applied'));
        $this->assertSame(30, collect($ok->json('data.draft.rows'))->firstWhere('slot', 12)['team_kills']);
    }

    public function test_memory_lists_what_was_learned_and_lets_the_organizer_forget_it(): void
    {
        [$organizer, $eventId] = $this->competition();
        $player = Player::query()->where('current_ign', 'SILKY')->firstOrFail();
        $alias = PlayerAlias::query()->create(['player_id' => $player->id, 'alias' => 'Silky Boy', 'alias_key' => 'silkyboy', 'source' => 'organizer']);

        $memory = $this->actingAs($organizer, 'sanctum')->getJson("/api/v1/manage/events/{$eventId}/intake/memory")->assertOk()->json('data');
        $this->assertSame('Silky Boy', $memory['aliases'][0]['alias']);
        $this->assertSame('SILKY', $memory['aliases'][0]['player']);

        $this->actingAs($organizer, 'sanctum')->putJson("/api/v1/manage/events/{$eventId}/intake/rulings", ['kind' => 'wrong_slot_zero', 'active' => true])->assertOk();
        $this->actingAs($organizer, 'sanctum')->deleteJson("/api/v1/manage/events/{$eventId}/intake/aliases/{$alias->id}")->assertOk();
        $this->assertDatabaseMissing('player_aliases', ['id' => $alias->id]);
        $this->assertDatabaseHas('intake_rulings', ['kind' => 'wrong_slot_zero', 'active' => true]);
    }

    private function upload($organizer, string $eventId, string $matchId, int $width = 1200): string
    {
        return $this->actingAs($organizer, 'sanctum')->post("/api/v1/manage/events/{$eventId}/intake/drafts", ['images' => [UploadedFile::fake()->image('board.png', $width, 800)], 'match_id' => $matchId], ['Accept' => 'application/json'])->json('data.id');
    }
}
