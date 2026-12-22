<?php

namespace Tests\Feature;

use App\Domain\Notifications\PushDelivery;
use App\Enums\Role;
use App\Enums\RoleScope;
use App\Models\DayRoom;
use App\Models\EventDay;
use App\Models\Player;
use App\Models\RoleAssignment;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsIntakeCompetition;
use Tests\TestCase;

final class RoomCodeTest extends TestCase
{
    use BuildsIntakeCompetition;
    use LazilyRefreshDatabase;

    /** @var list<array{payload: array<string, mixed>, endpoints: list<string>}> */
    private array $sent = [];

    private function fakePush(): void
    {
        $test = $this;
        $this->app->instance(PushDelivery::class, new class($test) extends PushDelivery
        {
            public function __construct(private object $test) {}

            public function configured(): bool
            {
                return true;
            }

            public function send(iterable $devices, array $payload): int
            {
                $endpoints = array_map(fn ($d) => $d->endpoint, is_array($devices) ? $devices : iterator_to_array($devices));
                $this->test->record($payload, $endpoints);

                return count($endpoints);
            }
        });
    }

    /** @param  array<string, mixed>  $payload @param  list<string>  $endpoints */
    public function record(array $payload, array $endpoints): void
    {
        $this->sent[] = ['payload' => $payload, 'endpoints' => $endpoints];
    }

    private function device(string $name, ?User $user, string $table = 'public_push_subscriptions'): void
    {
        $endpoint = 'https://fcm.googleapis.com/fcm/send/'.$name;
        DB::table($table)->insert(['user_id' => $user?->id, 'endpoint_hash' => hash('sha256', $endpoint), 'endpoint' => $endpoint, 'public_key' => 'k', 'auth_token' => 'a', 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_the_code_goes_to_captains_and_a_reminder_goes_to_everyone_else(): void
    {
        [$organizer, $eventId, , $kano] = $this->competition();
        $kano->update(['status' => 'active']);
        $captain = User::factory()->create();
        RoleAssignment::factory()->for($captain)->create(['role' => Role::ClanCaptain->value, 'scope_type' => RoleScope::Clan->value, 'scope_id' => $kano->clan_id]);
        $kano->update(['captain_user_id' => $captain->id]);
        $day = EventDay::query()->where('event_id', $eventId)->firstOrFail();
        $player = Player::query()->where('current_ign', 'GrBtness')->firstOrFail();
        $this->actingAs($captain, 'sanctum')->postJson("/api/v1/manage/registration/days/{$day->id}", ['squad_id' => $kano->id, 'slot_number' => 3, 'player_ids' => [$player->id]])->assertOk();
        $this->device('captain-phone', $captain);
        $this->device('visitor-phone', null);
        $this->device('organizer-phone', $organizer, 'admin_push_subscriptions');
        $this->fakePush();

        $this->actingAs($organizer, 'sanctum')->putJson("/api/v1/manage/rooms/days/{$day->id}", ['code' => '482913', 'password' => 'scrim7'])->assertOk()->assertJsonPath('data.sent.captains', 1);

        $this->assertCount(2, $this->sent);
        $this->assertStringContainsString('482913', $this->sent[0]['payload']['body']);
        $this->assertStringContainsString('scrim7', $this->sent[0]['payload']['body']);
        $this->assertSame(['https://fcm.googleapis.com/fcm/send/captain-phone'], $this->sent[0]['endpoints']);
        $this->assertStringNotContainsString('482913', $this->sent[1]['payload']['body']);
        $this->assertStringContainsString('captain will send it', $this->sent[1]['payload']['body']);
        $this->assertEqualsCanonicalizing(['https://fcm.googleapis.com/fcm/send/visitor-phone', 'https://fcm.googleapis.com/fcm/send/organizer-phone'], $this->sent[1]['endpoints']);
        $this->assertNotSame('scrim7', DB::table('day_rooms')->value('password'), 'the password is stored encrypted');
        $this->assertSame(1, DayRoom::query()->where('event_day_id', $day->id)->count());
    }

    public function test_only_organizers_can_set_a_room_and_captains_see_it_only_after_it_is_sent(): void
    {
        [$organizer, $eventId, , $kano] = $this->competition();
        $kano->update(['status' => 'active']);
        $captain = User::factory()->create();
        $kano->update(['captain_user_id' => $captain->id]);
        $day = EventDay::query()->where('event_id', $eventId)->firstOrFail();
        $day->update(['event_date' => now('Africa/Lagos')->toDateString()]);
        $player = Player::query()->where('current_ign', 'GrBtness')->firstOrFail();
        $this->actingAs($captain, 'sanctum')->postJson("/api/v1/manage/registration/days/{$day->id}", ['squad_id' => $kano->id, 'slot_number' => 3, 'player_ids' => [$player->id]])->assertOk();
        $this->fakePush();

        $this->actingAs($captain, 'sanctum')->putJson("/api/v1/manage/rooms/days/{$day->id}", ['code' => '1'])->assertForbidden();
        $this->actingAs($organizer, 'sanctum')->putJson("/api/v1/manage/rooms/days/{$day->id}", ['code' => '777', 'notify' => false])->assertOk()->assertJsonPath('data.sent', null);
        $seen = $this->actingAs($captain, 'sanctum')->getJson('/api/v1/manage/rooms')->assertOk()->json('data');
        $this->assertSame([], $seen);

        $this->actingAs($organizer, 'sanctum')->putJson("/api/v1/manage/rooms/days/{$day->id}", ['code' => '777'])->assertOk();
        $seen = $this->actingAs($captain, 'sanctum')->getJson('/api/v1/manage/rooms')->assertOk()->json('data');
        $this->assertCount(1, $seen, 'one room card per event day, not one per game');
        $this->assertSame($day->id, $seen[0]['day_id']);
        $this->assertSame('777', $seen[0]['room']['code']);
        $this->assertFalse($seen[0]['can_edit']);
        $this->assertCount(3, $seen[0]['games']);
        $this->assertSame($day->event_date->copy()->addDay()->toDateString(), substr($seen[0]['last_game_at'], 0, 10), 'the same day room covers the midnight Blackout game');
        $outsider = User::factory()->create();
        $this->assertSame([], $this->actingAs($outsider, 'sanctum')->getJson('/api/v1/manage/rooms')->assertOk()->json('data'));
        $this->assertSame(1, DayRoom::query()->where('event_day_id', $day->id)->count());
    }

    public function test_anyone_can_turn_on_alerts_and_a_signed_in_device_is_remembered_as_theirs(): void
    {
        $body = ['endpoint' => 'https://web.push.apple.com/abc123', 'keys' => ['p256dh' => 'p', 'auth' => 'a']];
        $this->postJson('/api/v1/push/subscriptions', $body)->assertOk();
        $this->assertNull(DB::table('public_push_subscriptions')->value('user_id'));
        $user = User::factory()->create();
        $this->actingAs($user, 'sanctum')->postJson('/api/v1/push/subscriptions', $body)->assertOk();
        $this->assertSame($user->id, (int) DB::table('public_push_subscriptions')->value('user_id'));
        $this->assertSame(1, DB::table('public_push_subscriptions')->count());
        $this->postJson('/api/v1/push/subscriptions', ['endpoint' => 'https://evil.example/x', 'keys' => ['p256dh' => 'p', 'auth' => 'a']])->assertStatus(422);
        $this->getJson('/api/v1/push/config')->assertOk()->assertJsonStructure(['data' => ['public_key']]);
    }
}
