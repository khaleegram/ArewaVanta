<?php

namespace App\Domain\Directory;

use App\Domain\Competition\OrganizationPermissions;
use App\Enums\Role;
use App\Enums\RoleScope;
use App\Models\Clan;
use App\Models\RoleAssignment;
use App\Models\Squad;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * A team's owner is the captain who runs it. Organizers and admins manage every team through their role,
 * so their own account is never recorded as a team's owner.
 */
final class TeamOwnership
{
    public function __construct(private readonly OrganizationPermissions $permissions) {}

    /** The owner for a team created by $actor: the actor when they are a captain of that clan, otherwise nobody yet. */
    public function ownerIdForNewTeam(User $actor, string $clanId): ?int
    {
        if ($this->permissions->canManageAll($actor)) {
            return null;
        }

        return $actor->hasRole(Role::ClanCaptain, RoleScope::Clan, $clanId) ? $actor->id : null;
    }

    /** Team names are free text, but two teams may not share one (ignoring case and spacing). */
    public function assertNameIsFree(string $name, ?string $exceptSquadId = null): void
    {
        $key = $this->key($name);
        $taken = Squad::query()->when($exceptSquadId, fn ($q) => $q->where('id', '!=', $exceptSquadId))->get(['id', 'name'])
            ->contains(fn (Squad $squad): bool => $this->key($squad->name) === $key);
        if ($taken) {
            throw ValidationException::withMessages(['name' => 'Another team already uses that name. Choose a different one.']);
        }
    }

    public function assign(Squad $squad, ?User $owner): Squad
    {
        if ($owner !== null) {
            if ($this->permissions->canManageAll($owner)) {
                throw ValidationException::withMessages(['user_id' => 'Admins and organizers manage teams through their role. Choose the captain who runs this team.']);
            }
            if (! $owner->hasRole(Role::ClanCaptain, RoleScope::Clan, $squad->clan_id)) {
                throw ValidationException::withMessages(['user_id' => 'That login is not a captain of this team’s clan, so it cannot own the team.']);
            }
        }
        $squad->forceFill(['captain_user_id' => $owner?->id])->save();

        return $squad;
    }

    /**
     * Finds teams recorded under an admin, an organizer or nobody and, where exactly one captain of the clan
     * exists, names that captain as the owner.
     *
     * @return list<array{squad_id: string, team: string, from: ?int, to: ?int, candidates: list<int>, status: string}>
     */
    public function reassignAdminOwned(bool $apply): array
    {
        $report = [];
        foreach (Squad::query()->with('clan:id,name')->where('status', 'active')->orderBy('clan_id')->orderBy('squad_number')->get() as $squad) {
            $current = $squad->captain_user_id === null ? null : User::query()->find($squad->captain_user_id);
            if ($current !== null && ! $this->permissions->canManageAll($current) && $current->hasRole(Role::ClanCaptain, RoleScope::Clan, $squad->clan_id)) {
                continue;
            }
            $candidates = $this->captainsOf($squad->clan_id);
            $status = count($candidates) === 1 ? 'assigned' : (count($candidates) === 0 ? 'no captain account' : 'several captains, choose one');
            $report[] = ['squad_id' => $squad->id, 'team' => $squad->clan->name.' · '.$squad->name, 'from' => $squad->captain_user_id, 'to' => count($candidates) === 1 ? $candidates[0] : null, 'candidates' => $candidates, 'status' => $status];
            if ($apply && count($candidates) === 1) {
                $squad->forceFill(['captain_user_id' => $candidates[0]])->save();
            }
        }

        return $report;
    }

    /** @return list<int> clan captains who are not admins or organizers */
    private function captainsOf(string $clanId): array
    {
        return RoleAssignment::query()->where('role', Role::ClanCaptain->value)->where('scope_type', RoleScope::Clan->value)->where('scope_id', $clanId)->pluck('user_id')->unique()
            ->filter(fn (int $id): bool => ($user = User::query()->find($id)) !== null && ! $this->permissions->canManageAll($user))->values()->all();
    }

    private function key(string $name): string
    {
        return mb_strtolower(preg_replace('/\s+/u', ' ', trim($name)) ?? '');
    }
}
