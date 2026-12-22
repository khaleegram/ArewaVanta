<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Enums\RoleScope;
use App\Models\Clan;
use App\Models\DayRegistrationPlayer;
use App\Models\EventDay;
use App\Models\Player;
use App\Models\Squad;
use App\Models\SquadMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\Concerns\BuildsIntakeCompetition;
use Tests\TestCase;

final class OpenDayRegistrationTest extends TestCase
{
    use BuildsIntakeCompetition;
    use LazilyRefreshDatabase;

    /** @return array{EventDay, Squad} */
    private function openDay(): array
    {
        [, $eventId, , $kano] = $this->competition();
        $this->app['auth']->forgetGuards();
        $day = EventDay::query()->where('event_id', $eventId)->firstOrFail();
        $kano->update(['status' => 'active']);

        return [$day, $kano];
    }

    /** @return array{token: string, user: User, squad: Squad} */
    private function signUpWithTeam(string $teamName, string $email = 'captain@example.com'): array
    {
        $response = $this->postJson('/api/v1/auth/register', [
            'name' => 'New Captain',
            'email' => $email,
            'password' => 'a sufficiently long password',
            'password_confirmation' => 'a sufficiently long password',
            'team_name' => $teamName,
        ])->assertCreated();

        $this->app['auth']->forgetGuards();
        $token = (string) $response->json('data.token');
        $user = User::query()->findOrFail($response->json('data.user.id'));
        $squad = Squad::query()->where('name', $teamName)->firstOrFail();

        return ['token' => $token, 'user' => $user, 'squad' => $squad];
    }

    public function test_the_public_registration_board_lists_open_days_without_requiring_an_account(): void
    {
        [$day] = $this->openDay();
        $response = $this->getJson('/api/v1/registration')->assertOk()->assertJsonPath('data.teams', []);
        $this->assertSame($day->id, $response->json('data.days.0.day.id'));
        $this->assertSame($day->event_id, $response->json('data.days.0.day.event_id'));
        $this->assertFalse($response->json('data.can_override'));
        $this->assertNotEmpty($response->json('data.days.0.slots'));
        $this->assertArrayHasKey('registration', $response->json('data.days.0.slots.0'));
    }

    public function test_a_visitor_can_sign_up_and_register_their_new_team_with_starter_names(): void
    {
        [$day] = $this->openDay();
        $account = $this->signUpWithTeam('New Stars');
        $squad = $account['squad'];
        $user = $account['user'];

        $this->assertSame($user->id, $squad->captain_user_id);
        $this->assertSame('active', $squad->status);
        $this->assertNotNull(Clan::query()->find($squad->clan_id));
        $this->assertTrue($user->hasRole(Role::ClanCaptain, RoleScope::Clan, $squad->clan_id));

        $this->withToken($account['token'])->postJson("/api/v1/manage/registration/days/{$day->id}", [
            'squad_id' => $squad->id,
            'slot_number' => 5,
            'player_ids' => [],
            'starter_names' => ['Alpha', 'Bravo', ''],
        ])->assertOk()->assertJsonPath('data.slot', 5);

        $starters = Player::query()->where('clan_id', $squad->clan_id)->where('status', 'active')->orderBy('current_ign')->pluck('current_ign')->all();
        $this->assertSame(['Alpha', 'Bravo'], $starters);
        $this->assertSame(2, SquadMembership::query()->where('squad_id', $squad->id)->whereNull('left_at')->count());
        $this->assertSame(2, DayRegistrationPlayer::query()->where('event_day_id', $day->id)->count());

        $board = $this->getJson('/api/v1/manage/registration')->assertOk()->json('data');
        $this->assertSame('New Stars', $board['teams'][0]['name']);
        $this->assertSame(5, $board['days'][0]['mine'][0]['slot']);
        $this->assertSame(['Alpha', 'Bravo'], collect($board['teams'][0]['pool'])->pluck('ign')->sort()->values()->all());

        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $public = $this->getJson('/api/v1/registration')->assertOk();
        $this->assertSame('New Stars', $public->json('data.days.0.slots.4.registration.team'));
        $this->assertStringNotContainsString('Alpha', (string) $public->getContent());
        $this->assertStringNotContainsString('Bravo', (string) $public->getContent());
    }

    public function test_a_signed_in_visitor_without_a_team_can_create_one_from_registration(): void
    {
        [$day] = $this->openDay();
        $user = User::factory()->create();
        $token = $user->createToken('test')->plainTextToken;

        $response = $this->withToken($token)->postJson('/api/v1/manage/registration/teams', ['name' => 'Shooting Stars'])
            ->assertCreated()
            ->assertJsonPath('data.name', 'Shooting Stars')
            ->assertJsonPath('data.owned', true);
        $squadId = (string) $response->json('data.id');

        $this->assertTrue($user->fresh()->hasRole(Role::ClanCaptain, RoleScope::Clan, $response->json('data.clan_id')));
        $this->withToken($token)->postJson("/api/v1/manage/registration/days/{$day->id}", [
            'squad_id' => $squadId,
            'slot_number' => 8,
            'player_ids' => [],
        ])->assertOk()->assertJsonPath('data.slot', 8);
    }

    public function test_team_names_remain_unique_and_other_accounts_cannot_manage_the_new_team(): void
    {
        [$day] = $this->openDay();
        $first = $this->signUpWithTeam('Night Owls', 'first@example.com');
        $this->app['auth']->forgetGuards();

        $this->postJson('/api/v1/auth/register', [
            'name' => 'Second Captain',
            'email' => 'second@example.com',
            'password' => 'a sufficiently long password',
            'password_confirmation' => 'a sufficiently long password',
            'team_name' => 'Night Owls',
        ])->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->assertSame(1, Squad::query()->where('name', 'Night Owls')->count());
        $this->assertDatabaseMissing('users', ['email' => 'second@example.com']);

        $intruder = User::factory()->create();
        $this->withToken($intruder->createToken('test')->plainTextToken)->postJson("/api/v1/manage/registration/days/{$day->id}", [
            'squad_id' => $first['squad']->id,
            'slot_number' => 4,
            'player_ids' => [],
        ])->assertForbidden();
    }

    public function test_private_events_are_not_exposed_on_the_public_registration_board(): void
    {
        [$day] = $this->openDay();
        $day->load('event');
        $day->event->update(['visibility' => 'private']);

        $this->getJson('/api/v1/registration')->assertOk()->assertJsonPath('data.days', []);
    }
}
