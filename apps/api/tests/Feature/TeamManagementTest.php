<?php

namespace Tests\Feature;

use App\Models\DayRegistration;
use App\Models\EventDay;
use App\Models\EventSquad;
use App\Models\Player;
use App\Models\Squad;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\Concerns\BuildsIntakeCompetition;
use Tests\TestCase;

final class TeamManagementTest extends TestCase
{
    use BuildsIntakeCompetition;
    use LazilyRefreshDatabase;

    /** @return array{token: string, user: User} */
    private function account(string $email = 'teams@example.com'): array
    {
        $response = $this->postJson('/api/v1/auth/register', [
            'name' => 'Team Manager',
            'email' => $email,
            'password' => 'a sufficiently long password',
            'password_confirmation' => 'a sufficiently long password',
        ])->assertCreated();
        $this->app['auth']->forgetGuards();

        return ['token' => (string) $response->json('data.token'), 'user' => User::query()->findOrFail($response->json('data.user.id'))];
    }

    /** @return array<string, mixed> */
    private function createTeam(string $token, string $name): array
    {
        return $this->withToken($token)->postJson('/api/v1/manage/teams', ['name' => $name])->assertCreated()->json('data');
    }

    public function test_an_account_can_list_create_read_rename_and_delete_teams(): void
    {
        $account = $this->account();
        $created = $this->createTeam($account['token'], 'Night Owls');
        $this->assertSame('Night Owls', $created['name']);
        $this->assertTrue($created['owned']);

        $list = $this->withToken($account['token'])->getJson('/api/v1/manage/teams')->assertOk()->json('data');
        $this->assertCount(1, $list);
        $this->assertSame('Night Owls', $list[0]['name']);

        $detail = $this->withToken($account['token'])->getJson("/api/v1/manage/teams/{$created['id']}")->assertOk()->json('data');
        $this->assertSame([], $detail['roster']);
        $this->assertSame([], $detail['pool']);
        $this->assertSame([], $detail['upcoming']);

        $renamed = $this->withToken($account['token'])->patchJson("/api/v1/manage/teams/{$created['id']}", ['name' => '  Dawn   Wolves '])
            ->assertOk()->assertJsonPath('data.name', 'Dawn Wolves')->json('data');
        $this->assertSame('Dawn Wolves', $renamed['name']);

        $deleted = $this->withToken($account['token'])->deleteJson("/api/v1/manage/teams/{$created['id']}")->assertOk()->json('data');
        $this->assertTrue($deleted['deleted']);
        $this->assertFalse($deleted['archived']);
        $this->assertDatabaseMissing('squads', ['id' => $created['id']]);
        $this->assertSame([], $this->withToken($account['token'])->getJson('/api/v1/manage/teams')->assertOk()->json('data'));

        $next = $this->createTeam($account['token'], 'Fresh Team');
        $this->assertSame($created['clan_id'], $next['clan_id'], 'the account player pool survives deleting its last team');
    }

    public function test_team_crud_is_scoped_to_its_account_and_names_stay_unique(): void
    {
        $owner = $this->account('owner@example.com');
        $team = $this->createTeam($owner['token'], 'Night Owls');
        $other = $this->account('other@example.com');

        $this->withToken($other['token'])->getJson("/api/v1/manage/teams/{$team['id']}")->assertForbidden();
        $this->withToken($other['token'])->patchJson("/api/v1/manage/teams/{$team['id']}", ['name' => 'Taken'])->assertForbidden();
        $this->withToken($other['token'])->deleteJson("/api/v1/manage/teams/{$team['id']}")->assertForbidden();
        $this->withToken($other['token'])->postJson('/api/v1/manage/teams', ['name' => 'Night Owls'])
            ->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->assertSame(1, Squad::query()->where('name', 'Night Owls')->count());
    }

    public function test_deleting_a_team_with_registration_history_archives_it_and_frees_its_slot(): void
    {
        [, $eventId, , $kano] = $this->competition();
        $this->app['auth']->forgetGuards();
        $day = EventDay::query()->where('event_id', $eventId)->firstOrFail();
        $kano->update(['status' => 'active']);
        $account = $this->account();
        $team = $this->createTeam($account['token'], 'History Team');

        $this->withToken($account['token'])->postJson("/api/v1/manage/registration/days/{$day->id}", [
            'squad_id' => $team['id'], 'slot_number' => 5, 'player_ids' => [], 'starter_names' => ['Alpha'],
        ])->assertOk();
        $player = Player::query()->where('clan_id', $team['clan_id'])->where('current_ign', 'Alpha')->firstOrFail();
        $this->assertDatabaseHas('day_registrations', ['squad_id' => $team['id'], 'slot_number' => 5]);

        $result = $this->withToken($account['token'])->deleteJson("/api/v1/manage/teams/{$team['id']}")->assertOk()->json('data');
        $this->assertTrue($result['archived']);
        $this->assertSame('archived', Squad::query()->findOrFail($team['id'])->status);
        $this->assertDatabaseMissing('day_registrations', ['squad_id' => $team['id']]);
        $this->assertSame('inactive', EventSquad::query()->where('squad_id', $team['id'])->value('status'));
        $this->assertSame('active', $player->fresh()->status);
        $this->assertSame($team['clan_id'], $player->fresh()->clan_id);
        $this->assertSame([], $this->withToken($account['token'])->getJson('/api/v1/manage/teams')->assertOk()->json('data'));
        $this->assertSame(0, DayRegistration::query()->where('squad_id', $team['id'])->count());
    }
}
