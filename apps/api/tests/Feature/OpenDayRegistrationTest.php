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

    /** @return array{token: string, user: User} */
    private function account(string $email = 'captain@example.com'): array
    {
        $response = $this->postJson('/api/v1/auth/register', [
            'name' => 'New Captain',
            'email' => $email,
            'password' => 'a sufficiently long password',
            'password_confirmation' => 'a sufficiently long password',
        ])->assertCreated();

        $this->app['auth']->forgetGuards();

        return ['token' => (string) $response->json('data.token'), 'user' => User::query()->findOrFail($response->json('data.user.id'))];
    }

    /** @return array{id: string, clan_id: string, name: string} */
    private function createTeam(string $token, string $name): array
    {
        return $this->withToken($token)->postJson('/api/v1/manage/registration/teams', ['name' => $name])
            ->assertCreated()
            ->assertJsonPath('data.name', $name)
            ->assertJsonPath('data.owned', true)
            ->json('data');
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

    public function test_account_creation_only_creates_an_account_and_team_creation_is_separate(): void
    {
        [$day] = $this->openDay();
        $account = $this->account();
        $user = $account['user'];
        $this->assertCount(0, $user->roleAssignments);
        $this->assertSame(0, Squad::query()->where('captain_user_id', $user->id)->count());

        $created = $this->createTeam($account['token'], 'Shooting Stars');
        $squad = Squad::query()->findOrFail($created['id']);
        $this->assertSame($user->id, $squad->captain_user_id);
        $this->assertSame('active', $squad->status);
        $this->assertTrue($user->fresh()->hasRole(Role::ClanCaptain, RoleScope::Clan, $created['clan_id']));

        $this->withToken($account['token'])->postJson("/api/v1/manage/registration/days/{$day->id}", [
            'squad_id' => $created['id'], 'slot_number' => 8, 'player_ids' => ['missing'],
        ])->assertUnprocessable();
    }

    public function test_all_teams_under_an_account_share_one_player_pool(): void
    {
        [$day] = $this->openDay();
        $account = $this->account();
        $first = $this->createTeam($account['token'], 'Night Owls');
        $second = $this->createTeam($account['token'], 'Dawn Wolves');

        $this->assertSame($first['clan_id'], $second['clan_id'], 'new teams reuse the account pool');

        $this->withToken($account['token'])->postJson("/api/v1/manage/registration/days/{$day->id}", [
            'squad_id' => $first['id'], 'slot_number' => 5, 'player_ids' => [], 'starter_names' => ['Alpha', 'Bravo'],
        ])->assertOk()->assertJsonPath('data.slot', 5);

        $pool = $this->withToken($account['token'])->getJson('/api/v1/manage/registration')->assertOk()->json('data.pool');
        $this->assertSame(['Alpha', 'Bravo'], collect($pool)->pluck('ign')->sort()->values()->all());
        $alpha = collect($pool)->firstWhere('ign', 'Alpha');
        $this->assertNotNull($alpha);

        $this->withToken($account['token'])->postJson("/api/v1/manage/registration/days/{$day->id}", [
            'squad_id' => $second['id'], 'slot_number' => 6, 'player_ids' => [], 'starter_names' => ['Charlie'],
        ])->assertOk()->assertJsonPath('data.slot', 6);
        $pool = $this->withToken($account['token'])->getJson('/api/v1/manage/registration')->assertOk()->json('data.pool');
        $this->assertContains('Charlie', collect($pool)->pluck('ign')->all());

        $this->withToken($account['token'])->deleteJson("/api/v1/manage/registration/days/{$day->id}/squads/{$first['id']}")->assertOk();
        $this->withToken($account['token'])->postJson("/api/v1/manage/registration/days/{$day->id}", [
            'squad_id' => $second['id'], 'slot_number' => 6, 'player_ids' => [$alpha['id']],
        ])->assertOk()->assertJsonPath('data.player_ids', [$alpha['id']]);
    }

    public function test_account_pool_spans_existing_teams_in_different_clans(): void
    {
        [$day] = $this->openDay();
        $account = $this->account();
        $first = $this->createTeam($account['token'], 'Pool Alpha');
        $otherClan = Clan::factory()->create(['name' => 'Existing Team Clan', 'tag' => 'ETC']);
        $otherTeam = Squad::factory()->create([
            'clan_id' => $otherClan->id, 'name' => 'Pool Beta', 'squad_number' => 1,
            'status' => 'active', 'captain_user_id' => $account['user']->id,
        ]);
        $player = Player::factory()->create(['clan_id' => $first['clan_id'], 'current_ign' => 'Pool Star']);

        $pool = $this->withToken($account['token'])->getJson('/api/v1/manage/registration')->assertOk()->json('data.pool');
        $this->assertContains($player->id, collect($pool)->pluck('id')->all());

        $this->withToken($account['token'])->postJson("/api/v1/manage/registration/days/{$day->id}", [
            'squad_id' => $otherTeam->id, 'slot_number' => 9, 'player_ids' => [$player->id],
        ])->assertOk()->assertJsonPath('data.player_ids', [$player->id]);
    }

    public function test_daily_registration_requires_a_team_and_at_least_one_player(): void
    {
        [$day] = $this->openDay();
        $account = $this->account();
        $team = $this->createTeam($account['token'], 'No Empty Lineups');

        $this->withToken($account['token'])->postJson("/api/v1/manage/registration/days/{$day->id}", [
            'squad_id' => $team['id'], 'slot_number' => 4, 'player_ids' => [],
        ])->assertUnprocessable()->assertJsonValidationErrors('player_ids');

        $this->withToken($account['token'])->postJson("/api/v1/manage/registration/days/{$day->id}", [
            'squad_id' => $team['id'], 'slot_number' => 4, 'player_ids' => [], 'starter_names' => ['', '   '],
        ])->assertUnprocessable()->assertJsonValidationErrors('player_ids');

        $this->withToken($account['token'])->postJson("/api/v1/manage/registration/days/{$day->id}", [
            'squad_id' => $team['id'], 'slot_number' => 4, 'player_ids' => [], 'starter_names' => ['Charlie'],
        ])->assertOk()->assertJsonPath('data.slot', 4);

        $this->assertSame(1, Player::query()->where('clan_id', $team['clan_id'])->where('current_ign', 'Charlie')->count());
        $this->assertSame(1, DayRegistrationPlayer::query()->where('event_day_id', $day->id)->count());
        $this->assertSame(1, SquadMembership::query()->where('squad_id', $team['id'])->whereNull('left_at')->count());
    }

    public function test_team_names_remain_unique_and_other_accounts_cannot_manage_a_new_team(): void
    {
        [$day] = $this->openDay();
        $first = $this->account('first@example.com');
        $team = $this->createTeam($first['token'], 'Night Owls');
        $this->assertSame(1, Squad::query()->where('name', 'Night Owls')->count());

        $second = $this->account('second@example.com');
        $this->withToken($second['token'])->postJson('/api/v1/manage/registration/teams', ['name' => 'Night Owls'])
            ->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->withToken($second['token'])->postJson("/api/v1/manage/registration/days/{$day->id}", [
            'squad_id' => $team['id'], 'slot_number' => 4, 'player_ids' => [],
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
