<?php

namespace Tests\Feature;

use App\Domain\Competition\Investigator\InvestigatorState;
use App\Domain\Competition\Investigator\InvestigatorTools;
use App\Enums\Role;
use App\Enums\RoleScope;
use App\Models\EventDay;
use App\Models\EventSquad;
use App\Models\MatchSquad;
use App\Models\Player;
use App\Models\RoleAssignment;
use App\Models\Squad;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\Concerns\BuildsIntakeCompetition;
use Tests\TestCase;

final class DayRegistrationTest extends TestCase
{
    use BuildsIntakeCompetition;
    use LazilyRefreshDatabase;

    /** @return array{User, EventDay, Squad, Squad, User, User} organizer, day, kano, sokoto, kano captain, sokoto captain */
    private function setUpDay(): array
    {
        [$organizer, $eventId, $matchId, $kano] = $this->competition();
        $day = EventDay::query()->where('event_id', $eventId)->firstOrFail();
        $sokoto = Squad::query()->where('name', 'Sokoto Storm')->firstOrFail();
        $kano->update(['status' => 'active']);
        $sokoto->update(['status' => 'active']);
        $kanoCaptain = User::factory()->create();
        $sokotoCaptain = User::factory()->create();
        foreach ([[$kanoCaptain, $kano], [$sokotoCaptain, $sokoto]] as [$user, $team]) {
            RoleAssignment::factory()->for($user)->create(['role' => Role::ClanCaptain->value, 'scope_type' => RoleScope::Clan->value, 'scope_id' => $team->clan_id]);
            $team->update(['captain_user_id' => $user->id]);
        }

        return [$organizer, $day, $kano, $sokoto, $kanoCaptain, $sokotoCaptain];
    }

    private function register(User $user, EventDay $day, $squad, int $slot, array $players = [])
    {
        return $this->actingAs($user, 'sanctum')->postJson("/api/v1/manage/registration/days/{$day->id}", ['squad_id' => $squad->id, 'slot_number' => $slot, 'player_ids' => $players]);
    }

    public function test_a_captain_takes_a_slot_and_starters_and_the_days_games_expect_the_team_there(): void
    {
        [, $day, $kano, , $kanoCaptain] = $this->setUpDay();
        $grb = Player::query()->where('current_ign', 'GrBtness')->firstOrFail();

        $this->register($kanoCaptain, $day, $kano, 7, [$grb->id])->assertOk()->assertJsonPath('data.slot', 7);

        $this->assertSame(1, EventSquad::query()->where('squad_id', $kano->id)->where('status', 'active')->count());
        $entries = MatchSquad::query()->where('squad_id', $kano->id)->get();
        $this->assertNotEmpty($entries);
        $this->assertTrue($entries->every(fn ($e) => $e->entry_status === 'expected' && $e->source_team_number === 7));
        $board = $this->actingAs($kanoCaptain, 'sanctum')->getJson('/api/v1/manage/registration')->assertOk()->json('data');
        $this->assertSame('Kano Reapers', $board['days'][0]['slots'][6]['registration']['team'] ?? null);
        $this->assertSame([$grb->id], $board['days'][0]['mine'][0]['player_ids']);
        $this->assertTrue($board['days'][0]['open']);
    }

    public function test_slots_are_first_come_and_a_player_starts_for_one_team_a_day(): void
    {
        [, $day, $kano, $sokoto, $kanoCaptain, $sokotoCaptain] = $this->setUpDay();
        $grb = Player::query()->where('current_ign', 'GrBtness')->firstOrFail();
        $silky = Player::query()->where('current_ign', 'SILKY')->firstOrFail();

        $this->register($kanoCaptain, $day, $kano, 3)->assertStatus(422)->assertJsonValidationErrors('player_ids');
        $this->register($kanoCaptain, $day, $kano, 3, [$grb->id])->assertOk();
        $this->register($sokotoCaptain, $day, $sokoto, 3, [$silky->id])->assertStatus(422)->assertJsonValidationErrors('slot_number');
        $this->register($sokotoCaptain, $day, $sokoto, 4, [$silky->id])->assertOk();
        $this->register($kanoCaptain, $day, $kano, 9, [$grb->id])->assertOk();
        $this->register($sokotoCaptain, $day, $sokoto, 3, [$silky->id])->assertOk();
        $this->assertDatabaseHas('day_registrations', ['squad_id' => $kano->id, 'slot_number' => 9]);

        $this->register($kanoCaptain, $day, $kano, 9, [$silky->id])->assertStatus(422)->assertJsonValidationErrors('player_ids');
        $this->register($kanoCaptain, $day, $kano, 9, ['a', 'b', 'c', 'd', 'e'])->assertStatus(422);
        $this->register($kanoCaptain, $day, $sokoto, 5, [$silky->id])->assertForbidden();
    }

    public function test_registration_locks_before_the_first_game_but_organizers_can_still_step_in(): void
    {
        [$organizer, $day, $kano, , $kanoCaptain] = $this->setUpDay();
        $grb = Player::query()->where('current_ign', 'GrBtness')->firstOrFail();
        $this->register($kanoCaptain, $day, $kano, 2, [$grb->id])->assertOk();

        $this->travelTo($day->event_date->copy()->setTime(22, 29, 0)->shiftTimezone($day->event->timezone));
        $this->register($kanoCaptain, $day, $kano, 5, [$grb->id])->assertOk();
        $this->travelTo($day->event_date->copy()->setTime(22, 31, 0)->shiftTimezone($day->event->timezone));
        $this->register($kanoCaptain, $day, $kano, 6, [$grb->id])->assertStatus(409);
        $this->actingAs($kanoCaptain, 'sanctum')->deleteJson("/api/v1/manage/registration/days/{$day->id}/squads/{$kano->id}")->assertStatus(409);
        $this->register($organizer, $day, $kano, 6, [$grb->id])->assertOk();
        $this->assertDatabaseHas('day_registrations', ['squad_id' => $kano->id, 'slot_number' => 6]);
    }

    public function test_cancelling_removes_the_team_from_the_days_games_and_frees_the_slot(): void
    {
        [, $day, $kano, $sokoto, $kanoCaptain, $sokotoCaptain] = $this->setUpDay();
        $grb = Player::query()->where('current_ign', 'GrBtness')->firstOrFail();
        $silky = Player::query()->where('current_ign', 'SILKY')->firstOrFail();
        $this->register($kanoCaptain, $day, $kano, 11, [$grb->id])->assertOk();

        $this->actingAs($kanoCaptain, 'sanctum')->deleteJson("/api/v1/manage/registration/days/{$day->id}/squads/{$kano->id}")->assertOk();

        $this->assertSame(0, MatchSquad::query()->where('squad_id', $kano->id)->count());
        $this->assertDatabaseMissing('day_registrations', ['squad_id' => $kano->id]);
        $this->register($sokotoCaptain, $day, $sokoto, 11, [$silky->id])->assertOk();
    }

    public function test_the_upcoming_wipe_clears_permanent_slots_but_not_weeks_with_results(): void
    {
        [, $day, $kano] = $this->setUpDay();
        $this->artisan('registration:wipe-upcoming')->assertSuccessful();
        $this->assertSame(1, EventSquad::query()->where('squad_id', $kano->id)->count());
        $this->artisan('registration:wipe-upcoming --apply')->assertSuccessful();
        $this->assertSame(0, EventSquad::query()->where('squad_id', $kano->id)->count());
    }

    public function test_the_investigator_can_read_a_days_registrations_and_a_teams_no_shows(): void
    {
        [, $day, $kano, , $kanoCaptain] = $this->setUpDay();
        $grb = Player::query()->where('current_ign', 'GrBtness')->firstOrFail();
        $this->register($kanoCaptain, $day, $kano, 3, [$grb->id])->assertOk();
        $tools = app(InvestigatorTools::class);
        $state = new InvestigatorState;

        $report = $tools->run('registration_report', ['date' => $day->event_date->toDateString()], null, $state);
        $this->assertSame(3, $report['data']['registered'][0]['slot']);
        $this->assertContains('GrBtness', $report['data']['registered'][0]['starters']);
        $this->assertContains('Sokoto Storm', $report['data']['not_registered']);

        $team = $tools->run('registration_report', ['squad_id' => $kano->id], null, $state);
        $this->assertTrue($team['data']['registrations'][0]['no_show']);
    }

    public function test_the_public_lobby_shows_slots_and_team_names_but_not_starters(): void
    {
        [, $day, $kano, , $kanoCaptain] = $this->setUpDay();
        $day->event->update(['visibility' => 'public']);
        $day->update(['event_date' => now('Africa/Lagos')->toDateString()]);
        $grb = Player::query()->where('current_ign', 'GrBtness')->firstOrFail();
        $this->register($kanoCaptain, $day, $kano, 4, [$grb->id])->assertOk();

        $lobby = $this->getJson('/api/v1/lobby')->assertOk()->json('data');
        $this->assertSame(1, $lobby['registered']);
        $this->assertSame(['slot' => 4, 'team' => 'Kano Reapers', 'team_slug' => $kano->slug], $lobby['slots'][0]);
        $this->assertStringNotContainsString('GrBtness', json_encode($lobby));
        $this->assertNotEmpty($lobby['games']);
        $this->assertSame('23:00', substr($lobby['first_game_at'], 11, 5));
        $this->assertSame('23:30', substr($lobby['games'][1]['starts_at'], 11, 5));
    }
}
