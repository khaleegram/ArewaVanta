<?php

namespace App\Http\Controllers\Api\V1\Manage;

use App\Domain\Competition\OrganizationPermissions;
use App\Domain\Competition\Registration\DayRegistrations;
use App\Domain\Competition\Registration\SelfServiceTeams;
use App\Domain\Directory\TeamOwnership;
use App\Domain\Notifications\AdminActivity;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\DayRegistration;
use App\Models\EventSquad;
use App\Models\EventSquadSubmission;
use App\Models\MatchSquad;
use App\Models\MatchSquadResult;
use App\Models\Player;
use App\Models\Squad;
use App\Models\SquadMembership;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class TeamController extends Controller
{
    public function __construct(
        private readonly DayRegistrations $registrations,
        private readonly OrganizationPermissions $permissions,
        private readonly TeamOwnership $ownership,
    ) {}

    /** All active teams this account can manage, with roster counts for the team manager. */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $teams = $this->registrations->teamsFor($user);
        $counts = SquadMembership::query()->whereIn('squad_id', $teams->pluck('id'))
            ->whereNull('left_at')
            ->whereHas('player', fn ($query) => $query->where('status', 'active'))
            ->selectRaw('squad_id, count(*) as aggregate')
            ->groupBy('squad_id')->pluck('aggregate', 'squad_id');

        return response()->json(['data' => $teams->map(fn (Squad $team): array => $this->teamData($user, $team, (int) ($counts[$team->id] ?? 0)))->values()], headers: ['Cache-Control' => 'private, no-store']);
    }

    public function store(Request $request, SelfServiceTeams $teams): JsonResponse
    {
        $this->normalizeName($request);
        $data = $request->validate(['name' => ['bail', 'required', 'string', 'min:2', 'max:60']]);
        $team = $teams->create($request->user(), $data['name']);

        return response()->json(['data' => $this->teamData($request->user(), $team->load('clan:id,name', 'captain:id,name'), 0)], 201);
    }

    public function show(Request $request, Squad $squad): JsonResponse
    {
        $this->authorizeTeam($request->user(), $squad);
        $squad->load('clan:id,name,tag', 'captain:id,name');
        $roster = $squad->memberships()->with('player:id,current_ign,status')->whereNull('left_at')->orderBy('joined_at')->get()
            ->filter(fn (SquadMembership $membership): bool => $membership->player?->status === 'active')
            ->map(static fn (SquadMembership $membership): array => [
                'membership_id' => $membership->id, 'player_id' => $membership->player_id,
                'ign' => $membership->player->current_ign, 'joined_at' => $membership->joined_at?->toIso8601String(),
            ])->values();
        $poolClans = $this->permissions->canManageAll($request->user())
            ? [$squad->clan_id]
            : $this->registrations->accountPoolClanIds($request->user());
        $pool = Player::query()->where('status', 'active')->whereIn('clan_id', $poolClans)
            ->orderBy('current_ign')->get(['id', 'current_ign'])
            ->map(static fn (Player $player): array => ['id' => $player->id, 'ign' => $player->current_ign])->values();
        $upcoming = DayRegistration::query()->with('day.event:id,title')->where('squad_id', $squad->id)
            ->whereHas('day', fn ($query) => $query->whereDate('event_date', '>=', now()->toDateString()))
            ->orderBy('slot_number')->get()
            ->map(static fn (DayRegistration $registration): array => [
                'day_id' => $registration->event_day_id,
                'date' => $registration->day->event_date->toDateString(),
                'event' => $registration->day->event?->title,
                'slot' => $registration->slot_number,
            ])->values();

        return response()->json(['data' => $this->teamData($request->user(), $squad, $roster->count()) + [
            'owner' => $squad->captain?->name,
            'roster' => $roster,
            'pool' => $pool,
            'upcoming' => $upcoming,
        ]], headers: ['Cache-Control' => 'private, no-store']);
    }

    public function update(Request $request, Squad $squad): JsonResponse
    {
        $this->authorizeTeam($request->user(), $squad);
        $this->normalizeName($request);
        $data = $request->validate(['name' => ['bail', 'required', 'string', 'min:2', 'max:60']]);
        $this->ownership->assertNameIsFree($data['name'], $squad->id);
        $before = ['name' => $squad->name];
        $squad = DB::transaction(function () use ($request, $squad, $data, $before): Squad {
            $squad = Squad::query()->lockForUpdate()->findOrFail($squad->id);
            $squad->name = $data['name'];
            $squad->save();
            $this->audit($request->user(), 'team.updated', $squad->id, $before, ['name' => $squad->name]);
            return $squad->load('clan:id,name,tag', 'captain:id,name');
        });
        app(AdminActivity::class)->record($request->user(), $request->user()->name.' renamed team '.$before['name'].' to '.$squad->name.'.');

        return response()->json(['data' => $this->teamData($request->user(), $squad, $this->rosterCount($squad))]);
    }

    /**
     * Delete a team with no history; teams with recorded history are archived so
     * results and player records remain intact while the team leaves active lists.
     */
    public function destroy(Request $request, Squad $squad): JsonResponse
    {
        $user = $request->user();
        $this->authorizeTeam($user, $squad);

        $upcoming = DayRegistration::query()->with('day.event')->where('squad_id', $squad->id)->get()
            ->filter(fn (DayRegistration $registration): bool => $registration->day !== null
                && $registration->day->event_date->toDateString() >= now()->toDateString())
            ->values();
        foreach ($upcoming as $registration) {
            $day = $registration->day->loadMissing('event');
            if (! $this->registrations->canOverride($user, $day) && ! $this->registrations->isOpen($day)) {
                abort(409, 'This team has a locked upcoming registration. Ask an organizer to cancel it before deleting the team.');
            }
        }
        foreach ($upcoming as $registration) {
            $this->registrations->cancel($user, $registration->day->loadMissing('event'), $squad);
        }

        $hasHistory = MatchSquadResult::query()->where('squad_id', $squad->id)->exists()
            || MatchSquad::query()->where('squad_id', $squad->id)->exists()
            || EventSquad::query()->where('squad_id', $squad->id)->exists()
            || EventSquadSubmission::query()->where('squad_id', $squad->id)->exists()
            || DayRegistration::query()->where('squad_id', $squad->id)->exists();

        $archived = $hasHistory;
        DB::transaction(function () use ($request, $squad, $hasHistory): void {
            $squad = Squad::query()->lockForUpdate()->findOrFail($squad->id);
            if ($hasHistory) {
                $squad->forceFill(['status' => 'archived'])->save();
                SquadMembership::query()->where('squad_id', $squad->id)->whereNull('left_at')->update(['left_at' => now()]);
                $this->audit($request->user(), 'team.archived', $squad->id, ['status' => 'active'], ['status' => 'archived']);
                return;
            }
            SquadMembership::query()->where('squad_id', $squad->id)->delete();
            $this->audit($request->user(), 'team.deleted', $squad->id, ['name' => $squad->name, 'clan_id' => $squad->clan_id], []);
            $squad->delete();
        });
        app(AdminActivity::class)->record($request->user(), $request->user()->name.' '.($archived ? 'archived' : 'deleted').' team '.$squad->name.'.');

        return response()->json(['data' => [
            'deleted' => true,
            'archived' => $archived,
            'message' => $archived ? 'Team archived to keep its competition history.' : 'Team deleted.',
        ]]);
    }

    private function authorizeTeam(User $user, Squad $squad): void
    {
        abort_unless($this->registrations->canManageTeam($user, $squad), 403, 'You do not manage this team.');
    }

    private function rosterCount(Squad $squad): int
    {
        return SquadMembership::query()->where('squad_id', $squad->id)->whereNull('left_at')
            ->whereHas('player', fn ($query) => $query->where('status', 'active'))->count();
    }

    /** @return array<string, mixed> */
    private function teamData(User $user, Squad $team, int $rosterCount): array
    {
        return [
            'id' => $team->id, 'name' => $team->name, 'slug' => $team->slug,
            'clan_id' => $team->clan_id, 'clan' => $team->clan?->name,
            'owned' => $team->captain_user_id === $user->id, 'status' => $team->status,
            'squad_number' => $team->squad_number, 'roster_count' => $rosterCount,
            'created_at' => $team->created_at?->toIso8601String(),
        ];
    }

    private function normalizeName(Request $request): void
    {
        if (is_string($request->input('name'))) {
            $request->merge(['name' => trim((string) preg_replace('/\s+/u', ' ', $request->input('name')))]);
        }
    }

    /** @param array<string, mixed>|null $before @param array<string, mixed> $after */
    private function audit(User $actor, string $action, string $squadId, ?array $before, array $after): void
    {
        AuditLog::query()->create([
            'actor_user_id' => $actor->id, 'action' => $action, 'entity_type' => 'squad',
            'entity_id' => $squadId, 'before_data' => $before, 'after_data' => $after,
            'reason' => null, 'occurred_at' => now(),
        ]);
    }
}
