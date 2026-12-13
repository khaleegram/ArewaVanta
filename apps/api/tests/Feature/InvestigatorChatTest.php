<?php

namespace Tests\Feature;

use App\Models\Player;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\BuildsIntakeCompetition;
use Tests\TestCase;

final class InvestigatorChatTest extends TestCase
{
    use BuildsIntakeCompetition;
    use LazilyRefreshDatabase;

    public function test_the_chat_traces_a_player_through_tools_and_streams_the_steps(): void
    {
        [$organizer, $eventId, $matchId] = $this->competition();
        $this->reader();
        $id = $this->actingAs($organizer, 'sanctum')->post("/api/v1/manage/events/{$eventId}/intake/drafts", ['images' => [UploadedFile::fake()->image('b.png', 1200, 800)], 'match_id' => $matchId], ['Accept' => 'application/json'])->json('data.id');
        $this->actingAs($organizer, 'sanctum')->postJson("/api/v1/manage/intake/drafts/{$id}/publish")->assertOk();
        $silky = Player::query()->where('current_ign', 'SILKY')->firstOrFail();

        app()->forgetInstance(Factory::class);
        Http::clearResolvedInstance(Factory::class);
        $call = fn (string $name, array $args) => ['choices' => [['message' => ['content' => '', 'tool_calls' => [['id' => 'c'.$name, 'type' => 'function', 'function' => ['name' => $name, 'arguments' => json_encode($args)]]]]]]];
        Http::fake(['https://api.deepseek.com/chat/completions' => Http::sequence()
            ->push($call('find_players', ['query' => 'silky']))
            ->push($call('player_report', ['player_id' => $silky->id]))
            ->push(['choices' => [['message' => ['content' => '**SILKY** has 7 kills in 1 game.']]]])]);

        $chat = $this->actingAs($organizer, 'sanctum')->postJson('/api/v1/manage/assistant/chats', ['event_id' => $eventId])->assertCreated()->json('data.id');
        $body = $this->actingAs($organizer, 'sanctum')->post("/api/v1/manage/assistant/chats/{$chat}/messages", ['text' => 'Why are SILKY kills low?'], ['Accept' => 'text/event-stream'])->streamedContent();

        $this->assertStringContainsString('"type":"step"', $body);
        $this->assertStringContainsString('SILKY', $body);
        $this->assertStringContainsString('"type":"answer"', $body);
        $stored = $this->actingAs($organizer, 'sanctum')->getJson("/api/v1/manage/assistant/chats/{$chat}")->json('data');
        $this->assertCount(2, $stored['messages']);
        $this->assertSame('table', $stored['messages'][1]['cards'][1]['type']);
        $this->assertSame(7, $stored['messages'][1]['cards'][1]['rows'][0][3]);
        $this->assertSame('Why are SILKY kills low?', $stored['title']);
    }

    public function test_a_proposed_merge_only_runs_after_the_organizer_confirms(): void
    {
        [$organizer, $eventId] = $this->competition();
        $keep = Player::query()->where('current_ign', 'SILKY')->firstOrFail();
        $twin = Player::factory()->create(['current_ign' => 'SILKY2', 'clan_id' => $keep->clan_id]);
        config(['services.deepseek.key' => 'test-key']);
        $call = ['choices' => [['message' => ['content' => '', 'tool_calls' => [['id' => 'p', 'type' => 'function', 'function' => ['name' => 'propose_action', 'arguments' => json_encode(['kind' => 'merge_players', 'source_id' => $twin->id, 'target_id' => $keep->id, 'summary' => 'SILKY2 is the same person.'])]]]]]]];
        Http::fake(['https://api.deepseek.com/chat/completions' => Http::sequence()->push($call)->push(['choices' => [['message' => ['content' => 'I can merge them — confirm below.']]]])]);
        $chat = $this->actingAs($organizer, 'sanctum')->postJson('/api/v1/manage/assistant/chats', ['event_id' => $eventId])->json('data.id');

        $this->actingAs($organizer, 'sanctum')->post("/api/v1/manage/assistant/chats/{$chat}/messages", ['text' => 'merge them'], ['Accept' => 'text/event-stream'])->streamedContent();
        $this->assertDatabaseHas('players', ['id' => $twin->id]);
        $actionId = $this->actingAs($organizer, 'sanctum')->getJson("/api/v1/manage/assistant/chats/{$chat}")->json('data.messages.1.cards.0.id');

        $this->actingAs($organizer, 'sanctum')->postJson("/api/v1/manage/assistant/chats/{$chat}/actions/{$actionId}/confirm")->assertOk()->assertJsonPath('data.status', 'done');
        $this->assertDatabaseMissing('players', ['id' => $twin->id]);
        $this->actingAs($organizer, 'sanctum')->postJson("/api/v1/manage/assistant/chats/{$chat}/actions/{$actionId}/confirm")->assertStatus(409);
    }

    public function test_only_organizers_can_use_the_chat_and_chats_are_private(): void
    {
        [$organizer] = $this->competition();
        $other = User::factory()->create();
        $this->actingAs($other, 'sanctum')->postJson('/api/v1/manage/assistant/chats')->assertForbidden();
        $chat = $this->actingAs($organizer, 'sanctum')->postJson('/api/v1/manage/assistant/chats')->json('data.id');
        $this->actingAs($other, 'sanctum')->getJson("/api/v1/manage/assistant/chats/{$chat}")->assertForbidden();
    }
}
