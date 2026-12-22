<?php

namespace App\Domain\Competition\Registration;

use App\Domain\Competition\OrganizationPermissions;
use App\Domain\Competition\ResultPermissions;
use App\Enums\Role;
use App\Enums\RoleScope;
use App\Models\AuditLog;
use App\Models\CompetitionMatch;
use App\Models\DayRegistration;
use App\Models\DayRegistrationPlayer;
use App\Models\EventDay;
use App\Models\EventSquad;
use App\Models\MatchSquad;
use App\Models\Player;
use App\Models\RoleAssignment;
use App\Models\Squad;
use App\Models\SquadMembership;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Daily registration. Each day a team takes one free slot (first come, first served) and names its starters.
 * Registering also lists the team as expected in that day's games, with the slot as its lobby number, so the
 * results screens and the screenshot reader know exactly who should be where.
 */
final class DayRegistrations
{
    public function __construct(private readonly OrganizationPermissions $organization, private readonly ResultPermissions $results) {}

    public function closesAt(EventDay $day): CarbonImmutable
    {
        if ($day->registration_closes_at !== null) {
            return CarbonImmutable::instance($day->registration_closes_at);
        }
        $timezone = $day->event->timezone ?: 'Africa/Lagos';

        return CarbonImmutable::parse($day->event_date->toDateString().' '.config('scrims.first_game_time'), $timezone)->subMinutes((int) config('scrims.lock_minutes_before'));
    }

    public function isOpen(EventDay $day): bool
    {
        return $day->event->skipped_at === null && now()->lessThan($this->closesAt($day));
    }

    public function capacity(EventDay $day): int
    {
        return max((int) config('scrims.slot_capacity'), (int) $day->event->squad_capacity);
    }

    public function canOverride(User $actor, EventDay $day): bool
    {
        return $this->results->canManage($actor, $day->event);
    }

    /** A team is run by its owner, by organizers, or (while it has no owner) by a captain of its clan. */
    public function canManageTeam(User $actor, Squad $squad): bool
    {
        if ($this->organization->canManageAll($actor)) {
            return true;
        }
        if ($squad->captain_user_id !== null) {
            return $squad->captain_user_id === $actor->id;
        }

        return $actor->hasRole(Role::ClanCaptain, RoleScope::Clan, $squad->clan_id);
    }

    /** @return Collection<int, Squad> */
    public function teamsFor(User $actor): Collection
    {
        return Squad::query()->with('clan:id,name,tag')->where('status', 'active')->orderBy('name')->get()->filter(fn (Squad $squad): bool => $this->canManageTeam($actor, $squad))->values();
    }

    /**
     * @param  list<string>  $playerIds
     * @param  list<string>  $starterNames
     */
    public function save(User $actor, EventDay $day, Squad $squad, int $slot, array $playerIds, array $starterNames = []): DayRegistration
    {
        abort_unless($this->canManageTeam($actor, $squad), 403, 'You do not run this team.');
        $override = $this->canOverride($actor, $day);
        $poolClanIds = $this->poolClanIds($actor, $squad);

        return DB::transaction(function () use ($actor, $day, $squad, $slot, $playerIds, $starterNames, $override, $poolClanIds): DayRegistration {
            $day = EventDay::query()->with('event')->lockForUpdate()->findOrFail($day->id);
            abort_if($day->event->skipped_at !== null, 409, 'This week is not being played.');
            abort_unless($override || $this->isOpen($day), 409, 'Registration for this day closed at '.$this->closesAt($day)->timezone($day->event->timezone ?: 'Africa/Lagos')->format('g:i A').'. Ask an organizer to add you.');
            if ($slot < 1 || $slot > $this->capacity($day)) {
                throw ValidationException::withMessages(['slot_number' => 'Choose a slot between 1 and '.$this->capacity($day).'.']);
            }
            $holder = DayRegistration::query()->with('squad:id,name')->where('event_day_id', $day->id)->where('slot_number', $slot)->where('squad_id', '!=', $squad->id)->first();
            if ($holder !== null) {
                throw ValidationException::withMessages(['slot_number' => "Slot {$slot} was just taken by {$holder->squad->name}. Pick another slot."]);
            }
            $playerIds = array_values(array_unique($playerIds));
            if (count($playerIds) > (int) config('scrims.starters')) {
                throw ValidationException::withMessages(['player_ids' => 'A team starts '.config('scrims.starters').' players. Everyone else in your pool counts as a sub.']);
            }
            if ($starterNames !== []) {
                $playerIds = array_values(array_unique([
                    ...$playerIds,
                    ...$this->resolveStarterNames($squad, $starterNames, $poolClanIds),
                ]));
                if (count($playerIds) > (int) config('scrims.starters')) {
                    throw ValidationException::withMessages(['starter_names' => 'A team starts '.config('scrims.starters').' players. Everyone else in your pool counts as a sub.']);
                }
            }
            if ($playerIds === []) {
                throw ValidationException::withMessages(['player_ids' => 'Choose or add at least one player for this team before registering.']);
            }
            $this->assertStarters($day, $squad, $playerIds, $override, $poolClanIds);

            $registration = DayRegistration::query()->where('event_day_id', $day->id)->where('squad_id', $squad->id)->first();
            $before = $registration === null ? null : ['slot' => $registration->slot_number, 'starters' => $registration->starters()->pluck('player_id')->all()];
            if ($registration === null) {
                $registration = DayRegistration::query()->create(['event_day_id' => $day->id, 'squad_id' => $squad->id, 'slot_number' => $slot, 'registered_by' => $actor->id]);
            } else {
                $registration->forceFill(['slot_number' => $slot, 'registered_by' => $actor->id])->save();
            }
            $registration->starters()->delete();
            foreach ($playerIds as $playerId) {
                DayRegistrationPlayer::query()->create(['day_registration_id' => $registration->id, 'event_day_id' => $day->id, 'player_id' => $playerId]);
            }
            $this->syncGames($actor, $day, $squad, $slot);
            $this->audit($actor, 'registration.saved', $registration->id, $before, ['day' => $day->event_date->toDateString(), 'squad' => $squad->name, 'slot' => $slot, 'starters' => $playerIds, 'override' => $override && ! $this->isOpen($day)]);

            return $registration->load('squad', 'starters');
        });
    }

    public function cancel(User $actor, EventDay $day, Squad $squad): void
    {
        abort_unless($this->canManageTeam($actor, $squad), 403, 'You do not run this team.');
        $override = $this->canOverride($actor, $day);
        DB::transaction(function () use ($actor, $day, $squad, $override): void {
            $day = EventDay::query()->with('event')->lockForUpdate()->findOrFail($day->id);
            abort_unless($override || $this->isOpen($day), 409, 'Registration for this day is closed. Ask an organizer.');
            $registration = DayRegistration::query()->where('event_day_id', $day->id)->where('squad_id', $squad->id)->first();
            abort_if($registration === null, 404, 'This team is not registered for that day.');
            $this->audit($actor, 'registration.cancelled', $registration->id, ['slot' => $registration->slot_number, 'squad' => $squad->name], ['day' => $day->event_date->toDateString()]);
            $registration->delete();
            foreach ($day->matches as $match) {
                $hasResult = DB::table('match_squad_results')->join('match_result_revisions as r', 'r.id', '=', 'match_squad_results.revision_id')->where('r.match_id', $match->id)->where('match_squad_results.squad_id', $squad->id)->exists();
                if (! $hasResult) {
                    MatchSquad::query()->where('match_id', $match->id)->where('squad_id', $squad->id)->delete();
                }
            }
            $stillPlaying = DayRegistration::query()->where('squad_id', $squad->id)->whereIn('event_day_id', EventDay::query()->where('event_id', $day->event_id)->select('id'))->exists()
                || MatchSquad::query()->where('squad_id', $squad->id)->whereIn('match_id', CompetitionMatch::query()->whereIn('event_day_id', EventDay::query()->where('event_id', $day->event_id)->select('id'))->select('id'))->exists();
            if (! $stillPlaying) {
                EventSquad::query()->where('event_id', $day->event_id)->where('squad_id', $squad->id)->update(['status' => 'inactive']);
            }
        });
    }

    /** @return array<string, mixed> */
    public function board(EventDay $day, bool $withStarters): array
    {
        $day->loadMissing('event');
        $registrations = DayRegistration::query()->with(['squad:id,name,clan_id,captain_user_id', 'squad.clan:id,name', 'starters.player:id,current_ign'])->where('event_day_id', $day->id)->get();
        $slots = [];
        for ($n = 1; $n <= $this->capacity($day); $n++) {
            $r = $registrations->firstWhere('slot_number', $n);
            $slots[] = ['slot' => $n, 'registration' => $r === null ? null : [
                'id' => $r->id, 'squad_id' => $r->squad_id, 'team' => $r->squad->name, 'clan' => $r->squad->clan?->name, 'starter_count' => $r->starters->count(),
                'starters' => $withStarters ? $r->starters->map(fn ($s): array => ['id' => $s->player_id, 'ign' => $s->player?->current_ign])->all() : null,
            ]];
        }

        return ['day' => ['id' => $day->id, 'date' => $day->event_date->toDateString(), 'label' => $day->label, 'event' => $day->event->title, 'event_id' => $day->event_id, 'timezone' => $day->event->timezone ?: 'Africa/Lagos'],
            'closes_at' => $this->closesAt($day)->toIso8601String(), 'open' => $this->isOpen($day), 'capacity' => $this->capacity($day), 'registered' => $registrations->count(), 'slots' => $slots];
    }

    /** @param  list<string>  $names @param  list<string>  $poolClanIds @return list<string> */
    private function resolveStarterNames(Squad $squad, array $names, array $poolClanIds = []): array
    {
        $ids = [];
        $poolClanIds = $poolClanIds === [] ? [$squad->clan_id] : $poolClanIds;
        foreach ($names as $rawName) {
            if (! is_string($rawName)) {
                continue;
            }
            $name = trim((string) preg_replace('/\s+/u', ' ', $rawName));
            if ($name === '') {
                continue;
            }
            if (mb_strlen($name) > 100) {
                throw ValidationException::withMessages(['starter_names' => 'A starter name can be at most 100 characters.']);
            }
            $player = Player::query()->whereIn('clan_id', $poolClanIds)->where('status', 'active')
                ->whereRaw('LOWER(current_ign) = ?', [Str::lower($name)])->orderBy('id')->first();
            if ($player === null) {
                $player = Player::query()->create([
                    'clan_id' => $squad->clan_id, 'current_ign' => $name, 'normalized_uid' => null, 'status' => 'active',
                ]);
                SquadMembership::query()->create([
                    'squad_id' => $squad->id, 'player_id' => $player->id, 'joined_at' => now(),
                ]);
            }
            $ids[] = $player->id;
        }

        return array_values(array_unique($ids));
    }

    /** @return list<string> The clans whose players make up this account's player pool. */
    public function accountPoolClanIds(User $actor): array
    {
        if ($this->organization->canManageAll($actor)) {
            return Squad::query()->where('status', 'active')->pluck('clan_id')->unique()->values()->all();
        }

        $owned = Squad::query()->where('captain_user_id', $actor->id)->pluck('clan_id');
        $captained = RoleAssignment::query()->where('user_id', $actor->id)
            ->where('role', Role::ClanCaptain->value)->where('scope_type', RoleScope::Clan->value)
            ->pluck('scope_id');
        $managed = $this->teamsFor($actor)->pluck('clan_id');

        return $owned->merge($captained)->merge($managed)->filter()->unique()->values()->all();
    }

    /** @return list<string> */
    private function poolClanIds(User $actor, Squad $squad): array
    {
        return collect($this->accountPoolClanIds($actor))->push($squad->clan_id)->unique()->values()->all();
    }

    /** @param  list<string>  $playerIds @param  list<string>  $poolClanIds */
    private function assertStarters(EventDay $day, Squad $squad, array $playerIds, bool $override, array $poolClanIds): void
    {
        if ($playerIds === []) {
            return;
        }
        $players = Player::query()->whereIn('id', $playerIds)->get()->keyBy('id');
        foreach ($playerIds as $id) {
            $player = $players->get($id);
            if ($player === null || $player->status !== 'active') {
                throw ValidationException::withMessages(['player_ids' => 'One of those players is not available.']);
            }
            if (! $override && ! in_array($player->clan_id, $poolClanIds, true)) {
                throw ValidationException::withMessages(['player_ids' => "{$player->current_ign} is not in your account player pool."]);
            }
            $elsewhere = DayRegistrationPlayer::query()->with('registration.squad:id,name')->where('event_day_id', $day->id)->where('player_id', $id)
                ->whereHas('registration', fn ($q) => $q->where('squad_id', '!=', $squad->id))->first();
            if ($elsewhere !== null) {
                throw ValidationException::withMessages(['player_ids' => "{$player->current_ign} already starts for {$elsewhere->registration->squad->name} that day."]);
            }
        }
    }

    private function syncGames(User $actor, EventDay $day, Squad $squad, int $slot): void
    {
        $entry = EventSquad::query()->firstOrCreate(['event_id' => $day->event_id, 'squad_id' => $squad->id], ['status' => 'active', 'slot_number' => null, 'added_by' => $actor->id]);
        if ($entry->status !== 'active') {
            $entry->update(['status' => 'active']);
        }
        foreach ($day->matches as $match) {
            MatchSquad::query()->updateOrCreate(['match_id' => $match->id, 'squad_id' => $squad->id], ['entry_status' => 'expected', 'source_team_number' => $slot]);
        }
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>  $after
     */
    private function audit(User $actor, string $action, string $id, ?array $before, array $after): void
    {
        AuditLog::query()->create(['actor_user_id' => $actor->id, 'action' => $action, 'entity_type' => 'day_registration', 'entity_id' => $id, 'before_data' => $before, 'after_data' => $after, 'reason' => null, 'occurred_at' => now()]);
    }
}
