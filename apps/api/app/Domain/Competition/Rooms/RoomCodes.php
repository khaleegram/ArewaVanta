<?php

namespace App\Domain\Competition\Rooms;

use App\Domain\Competition\Registration\DayRegistrations;
use App\Domain\Notifications\PushDelivery;
use App\Enums\Role;
use App\Enums\RoleScope;
use App\Models\AuditLog;
use App\Models\CompetitionMatch;
use App\Models\DayRegistration;
use App\Models\MatchRoom;
use App\Models\Squad;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The custom-room code and password for one game. Saving can alert people: the captains get the code and
 * password; every other device gets a short "the room code has dropped" note so they know to ask their captain.
 */
final class RoomCodes
{
    public function __construct(private readonly DayRegistrations $registrations, private readonly PushDelivery $push) {}

    /** @param  array{code: string, password?: ?string, note?: ?string}  $data */
    public function save(User $actor, CompetitionMatch $match, array $data): MatchRoom
    {
        $match->loadMissing('day.event');
        abort_unless($this->registrations->canOverride($actor, $match->day), 403);

        return DB::transaction(function () use ($actor, $match, $data): MatchRoom {
            $room = MatchRoom::query()->where('match_id', $match->id)->first();
            $before = $room === null ? null : ['code' => $room->code, 'note' => $room->note];
            $attributes = ['code' => trim($data['code']), 'password' => ($data['password'] ?? null) === '' ? null : ($data['password'] ?? null), 'note' => ($data['note'] ?? null) === '' ? null : ($data['note'] ?? null)];
            if ($room === null) {
                $room = MatchRoom::query()->create($attributes + ['match_id' => $match->id, 'created_by' => $actor->id]);
            } else {
                $room->update($attributes);
            }
            AuditLog::query()->create(['actor_user_id' => $actor->id, 'action' => 'room.saved', 'entity_type' => 'match_room', 'entity_id' => $room->id, 'before_data' => $before, 'after_data' => ['code' => $room->code, 'match_id' => $match->id], 'reason' => null, 'occurred_at' => now()]);

            return $room;
        });
    }

    /**
     * Push the room to captains and the "dropped" note to everyone else.
     *
     * @return array{captains: int, others: int, captain_devices: int, other_devices: int}
     */
    public function notify(MatchRoom $room, bool $everyCaptain = false): array
    {
        $match = $room->match()->with('day.event')->firstOrFail();
        $captainIds = $this->captainIds($match, $everyCaptain);
        $devices = $this->push->devices();
        $captainDevices = $devices->filter(fn (object $d): bool => $d->user_id !== null && in_array((int) $d->user_id, $captainIds, true))->values();
        $otherDevices = $devices->reject(fn (object $d): bool => $d->user_id !== null && in_array((int) $d->user_id, $captainIds, true))->values();
        $game = 'G'.$match->match_index;
        $secret = $room->password === null ? '' : ' · Password '.$room->password;
        $url = '/manage/register#room';
        $captains = $this->push->send($captainDevices, ['title' => "Room code · {$game}", 'body' => 'Code '.$room->code.$secret.($room->note ? ' · '.$room->note : ''), 'url' => $url, 'tag' => 'room-'.$match->id, 'sticky' => true]);
        $others = $this->push->send($otherDevices, ['title' => "Room code dropped · {$game}", 'body' => 'The room code has dropped. Your captain will send it to you right away.', 'url' => '/', 'tag' => 'room-'.$match->id, 'sticky' => false]);
        $room->forceFill(['notified_at' => now(), 'notified_count' => $captains + $others])->save();

        return ['captains' => $captains, 'others' => $others, 'captain_devices' => $captainDevices->count(), 'other_devices' => $otherDevices->count()];
    }

    /**
     * Captains of the teams registered for the game's day. Without registrations (or when asked) every captain.
     *
     * @return list<int>
     */
    public function captainIds(CompetitionMatch $match, bool $everyCaptain): array
    {
        $teamIds = DayRegistration::query()->where('event_day_id', $match->event_day_id)->pluck('squad_id');
        $squads = $everyCaptain || $teamIds->isEmpty() ? Squad::query()->where('status', 'active') : Squad::query()->whereIn('id', $teamIds);
        $owners = (clone $squads)->whereNotNull('captain_user_id')->pluck('captain_user_id')->map(fn ($id): int => (int) $id);
        $clanIds = (clone $squads)->whereNull('captain_user_id')->pluck('clan_id')->unique()->all();
        $clanCaptains = $clanIds === [] ? collect() : User::query()->whereHas('roleAssignments', fn ($q) => $q->where('role', Role::ClanCaptain->value)->where('scope_type', RoleScope::Clan->value)->whereIn('scope_id', $clanIds))->pluck('id')->map(fn ($id): int => (int) $id);

        return $owners->merge($clanCaptains)->unique()->values()->all();
    }

    /** Can this person read the room's code? Organizers, and captains of teams registered for that day. */
    public function canRead(User $user, CompetitionMatch $match): bool
    {
        $match->loadMissing('day.event');
        if ($this->registrations->canOverride($user, $match->day)) {
            return true;
        }

        return in_array($user->id, $this->captainIds($match, false), true) && DayRegistration::query()->where('event_day_id', $match->event_day_id)->exists();
    }
}
