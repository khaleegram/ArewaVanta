<?php

namespace App\Domain\Competition\Registration;

use App\Domain\Competition\OrganizationPermissions;
use App\Domain\Directory\TeamOwnership;
use App\Domain\Notifications\AdminActivity;
use App\Enums\Role;
use App\Enums\RoleScope;
use App\Models\AuditLog;
use App\Models\Clan;
use App\Models\RoleAssignment;
use App\Models\Squad;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * A team created from the public registration page. The organizer directory is no longer a gate:
 * a signed-in visitor gets a normal team they own, with a private backing clan so they can manage
 * their own player pool without seeing anyone else's players.
 */
final class SelfServiceTeams
{
    public function __construct(
        private readonly TeamOwnership $ownership,
        private readonly OrganizationPermissions $permissions,
    ) {}

    public function create(User $actor, string $name): Squad
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));
        if (mb_strlen($name) < 2 || mb_strlen($name) > 60) {
            throw ValidationException::withMessages(['name' => 'Enter a team name between 2 and 60 characters.']);
        }
        $this->ownership->assertNameIsFree($name);

        try {
            $squad = DB::transaction(function () use ($actor, $name): Squad {
                $clan = $this->accountClan($actor, $name);
                if (! $this->permissions->canManageAll($actor) && ! $actor->hasRole(Role::ClanCaptain, RoleScope::Clan, $clan->id)) {
                    RoleAssignment::query()->create([
                        'user_id' => $actor->id,
                        'role' => Role::ClanCaptain->value,
                        'scope_type' => RoleScope::Clan->value,
                        'scope_id' => $clan->id,
                        'assigned_by' => $actor->id,
                    ]);
                }

                $id = (string) Str::ulid();
                $squad = new Squad([
                    'clan_id' => $clan->id,
                    'name' => $name,
                    'squad_number' => ((int) $clan->squads()->max('squad_number')) + 1,
                    'slug' => $this->uniqueSlug($name, $id),
                    'tag' => null,
                    'status' => 'active',
                    'captain_user_id' => $this->ownership->ownerIdForNewTeam($actor, $clan->id),
                ]);
                $squad->id = $id;
                $squad->save();

                AuditLog::query()->create([
                    'actor_user_id' => $actor->id,
                    'action' => 'squad_registered',
                    'entity_type' => 'squad',
                    'entity_id' => $squad->id,
                    'before_data' => null,
                    'after_data' => [
                        'clan_id' => $clan->id,
                        'name' => $squad->name,
                        'squad_number' => $squad->squad_number,
                        'status' => 'active',
                        'self_service' => true,
                    ],
                    'reason' => null,
                    'occurred_at' => now(),
                ]);
                app(AdminActivity::class)->record($actor, $actor->name.' registered team '.$squad->name.'.');

                return $squad->load('clan');
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => 'That team name is already in use. Choose a different one.']);
        }

        return $squad;
    }

    /**
     * An account's teams share one player pool. Reuse the clan behind its first team (or an
     * existing captain role) so players added to one team are available to all its teams.
     */
    private function accountClan(User $actor, string $teamName): Clan
    {
        if (! $this->permissions->canManageAll($actor)) {
            $ownedTeam = Squad::query()->where('captain_user_id', $actor->id)->orderBy('created_at')->orderBy('id')->first();
            if ($ownedTeam !== null && ($clan = Clan::query()->find($ownedTeam->clan_id)) !== null) {
                return $clan;
            }
            $role = RoleAssignment::query()->where('user_id', $actor->id)
                ->where('role', Role::ClanCaptain->value)->where('scope_type', RoleScope::Clan->value)
                ->orderBy('created_at')->orderBy('id')->first();
            if ($role !== null && ($clan = Clan::query()->find($role->scope_id)) !== null) {
                return $clan;
            }
        }

        return $this->createBackingClan($actor, $teamName);
    }

    private function createBackingClan(User $actor, string $teamName): Clan
    {
        $id = (string) Str::ulid();
        $clan = new Clan([
            'name' => $this->uniqueClanName($teamName),
            'slug' => $this->uniqueClanSlug($teamName, $id),
            'tag' => null,
            'tags' => null,
            'status' => 'active',
            'created_by' => $actor->id,
        ]);
        $clan->id = $id;
        $clan->save();

        return $clan;
    }

    private function uniqueClanName(string $base): string
    {
        $candidate = mb_substr($base, 0, 120);
        for ($suffix = 1; Clan::query()->whereRaw('LOWER(name) = ?', [Str::lower($candidate)])->exists(); $suffix++) {
            $label = $suffix === 1 ? ' Team' : ' Team '.$suffix;
            $candidate = mb_substr($base, 0, 120 - mb_strlen($label)).$label;
        }

        return $candidate;
    }

    private function uniqueClanSlug(string $name, string $id): string
    {
        $slug = (Str::slug($name) ?: 'team').'-'.Str::lower(substr($id, -8));
        while (Clan::query()->where('slug', $slug)->exists()) {
            $slug = (Str::slug($name) ?: 'team').'-'.Str::lower((string) Str::ulid());
        }

        return $slug;
    }

    private function uniqueSlug(string $name, string $id): string
    {
        $slug = (Str::slug($name) ?: 'team').'-'.Str::lower(substr($id, -8));
        while (Squad::query()->where('slug', $slug)->exists()) {
            $slug = (Str::slug($name) ?: 'team').'-'.Str::lower((string) Str::ulid());
        }

        return $slug;
    }
}
