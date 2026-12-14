<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Enums\RoleScope;
use App\Models\Clan;
use App\Models\RoleAssignment;
use App\Models\Squad;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

final class TeamOwnershipTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function captainFor(Clan $clan): User
    {
        $captain = User::factory()->create();
        RoleAssignment::factory()->for($captain)->create(['role' => Role::ClanCaptain->value, 'scope_type' => RoleScope::Clan->value, 'scope_id' => $clan->id]);

        return $captain;
    }

    private function admin(): User
    {
        $admin = User::factory()->create();
        RoleAssignment::factory()->for($admin)->create(['role' => Role::Organizer->value, 'scope_type' => RoleScope::Global->value, 'scope_id' => '*']);

        return $admin;
    }

    public function test_a_team_an_admin_creates_has_no_owner_but_a_captains_own_team_does(): void
    {
        $clan = Clan::factory()->create(['name' => 'Kano Clan']);
        $admin = $this->admin();
        $captain = $this->captainFor($clan);

        $made = $this->actingAs($admin, 'sanctum')->postJson("/api/v1/manage/clans/{$clan->id}/squads", ['name' => 'Kano Reapers'])->assertCreated()->json('data.id');
        $this->assertNull(Squad::query()->findOrFail($made)->captain_user_id);
        $this->assertSame('Kano Reapers', Squad::query()->findOrFail($made)->name);

        $own = $this->actingAs($captain, 'sanctum')->postJson("/api/v1/manage/clans/{$clan->id}/squads", ['name' => 'Kano Night Shift'])->assertCreated()->json('data.id');
        $this->assertSame($captain->id, Squad::query()->findOrFail($own)->captain_user_id);
    }

    public function test_team_names_are_free_but_unique_and_can_be_changed_by_the_owner(): void
    {
        $clan = Clan::factory()->create();
        $captain = $this->captainFor($clan);
        $a = Squad::factory()->create(['status' => 'active', 'clan_id' => $clan->id, 'name' => 'Kano Reapers', 'squad_number' => 1]);
        $b = Squad::factory()->create(['status' => 'active', 'clan_id' => $clan->id, 'name' => 'Squad 2', 'squad_number' => 2]);
        $this->actingAs($captain, 'sanctum');

        $this->patchJson("/api/v1/manage/squads/{$b->id}", ['name' => ' kano  REAPERS '])->assertStatus(422)->assertJsonValidationErrors('name');
        $this->patchJson("/api/v1/manage/squads/{$b->id}", ['name' => 'Night Owls'])->assertOk()->assertJsonPath('data.name', 'Night Owls');
        $this->patchJson("/api/v1/manage/squads/{$b->id}", ['name' => 'Night Owls'])->assertOk();
        $this->patchJson("/api/v1/manage/squads/{$a->id}", ['squad_number' => 9])->assertStatus(422);
    }

    public function test_only_admins_hand_a_team_to_a_captain_of_its_clan_and_never_to_an_admin(): void
    {
        $clan = Clan::factory()->create();
        $other = Clan::factory()->create();
        $squad = Squad::factory()->create(['status' => 'active', 'clan_id' => $clan->id]);
        $captain = $this->captainFor($clan);
        $admin = $this->admin();

        $this->actingAs($captain, 'sanctum')->putJson("/api/v1/manage/squads/{$squad->id}/owner", ['user_id' => $captain->id])->assertForbidden();
        $this->actingAs($admin, 'sanctum')->putJson("/api/v1/manage/squads/{$squad->id}/owner", ['user_id' => $admin->id])->assertStatus(422);
        $this->actingAs($admin, 'sanctum')->putJson("/api/v1/manage/squads/{$squad->id}/owner", ['user_id' => $this->captainFor($other)->id])->assertStatus(422);
        $this->actingAs($admin, 'sanctum')->putJson("/api/v1/manage/squads/{$squad->id}/owner", ['user_id' => $captain->id])->assertOk();
        $this->assertSame($captain->id, $squad->refresh()->captain_user_id);
        $this->actingAs($admin, 'sanctum')->putJson("/api/v1/manage/squads/{$squad->id}/owner", ['user_id' => null])->assertOk();
        $this->assertNull($squad->refresh()->captain_user_id);
    }

    public function test_admin_owned_teams_move_to_the_one_captain_and_ambiguous_ones_are_left_for_a_choice(): void
    {
        $admin = $this->admin();
        $solo = Clan::factory()->create(['name' => 'Solo Clan']);
        $pair = Clan::factory()->create(['name' => 'Pair Clan']);
        $soloCaptain = $this->captainFor($solo);
        $this->captainFor($pair);
        $this->captainFor($pair);
        $mine = Squad::factory()->create(['status' => 'active', 'clan_id' => $solo->id, 'captain_user_id' => $admin->id]);
        $nobody = Squad::factory()->create(['status' => 'active', 'clan_id' => $solo->id, 'squad_number' => 2, 'captain_user_id' => null]);
        $either = Squad::factory()->create(['status' => 'active', 'clan_id' => $pair->id, 'captain_user_id' => $admin->id]);
        $fine = Squad::factory()->create(['status' => 'active', 'clan_id' => $solo->id, 'squad_number' => 3, 'captain_user_id' => $soloCaptain->id]);

        $this->artisan('teams:assign-owners')->assertSuccessful();
        $this->assertSame($admin->id, $mine->refresh()->captain_user_id);

        $this->artisan('teams:assign-owners --apply')->assertSuccessful();
        $this->assertSame($soloCaptain->id, $mine->refresh()->captain_user_id);
        $this->assertSame($soloCaptain->id, $nobody->refresh()->captain_user_id);
        $this->assertSame($admin->id, $either->refresh()->captain_user_id);
        $this->assertSame($soloCaptain->id, $fine->refresh()->captain_user_id);
    }
}
