<?php

namespace App\Domain\Competition\Rooms;

use App\Domain\Competition\Registration\DayRegistrations;
use App\Domain\Notifications\PushDelivery;
use App\Enums\Role;
use App\Enums\RoleScope;
use App\Models\AuditLog;
use App\Models\DayRegistration;
use App\Models\DayRoom;
use App\Models\EventDay;
use App\Models\Squad;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * One custom-room code and password for an entire event day. All games that day — including the
 * third Blackout game that starts at midnight — use the same code. Saving can alert people: the
 * captains get the code and password; every other device gets a short note that it dropped.
 */
final class RoomCodes
{
    public function __construct(private readonly DayRegistrations $registrations, private readonly PushDelivery $push) {}

    /** @param  array{code: string, password?: ?string, note?: ?string}  $data */
    public function save(User $actor, EventDay $day, array $data): DayRoom
    {
        $day->loadMissing('event');
        abort_unless($this->registrations->canOverride($actor, $day), 403);

        return DB::transaction(function () use ($actor, $day, $data): DayRoom {
            $day = EventDay::query()->lockForUpdate()->findOrFail($day->id);
            $room = DayRoom::query()->where('event_day_id', $day->id)->first();
            $before = $room === null ? null : ['code' => $room->code, 'note' => $room->note];
            $attributes = ['code' => trim($data['code']), 'password' => ($data['password'] ?? null) === '' ? null : ($data['password'] ?? null), 'note' => ($data['note'] ?? null) === '' ? null : ($data['note'] ?? null)];
            if ($room === null) {
                $room = DayRoom::query()->create($attributes + ['event_day_id' => $day->id, 'created_by' => $actor->id]);
            } else {
                $room->update($attributes);
            }
            AuditLog::query()->create(['actor_user_id' => $actor->id, 'action' => 'room.saved', 'entity_type' => 'day_room', 'entity_id' => $room->id, 'before_data' => $before, 'after_data' => ['code' => $room->code, 'event_day_id' => $day->id], 'reason' => null, 'occurred_at' => now()]);

            return $room;
        });
    }

    /**
     * Push the day's room to captains and the "dropped" note to everyone else.
     *
     * @return array{captains: int, others: int, captain_devices: int, other_devices: int}
     */
    public function notify(DayRoom $room, bool $everyCaptain = false): array
    {
        $day = $room->day()->with('event')->firstOrFail();
        $captainIds = $this->captainIds($day, $everyCaptain);
        $devices = $this->push->devices();
        $captainDevices = $devices->filter(fn (object $d): bool => $d->user_id !== null && in_array((int) $d->user_id, $captainIds, true))->values();
        $otherDevices = $devices->reject(fn (object $d): bool => $d->user_id !== null && in_array((int) $d->user_id, $captainIds, true))->values();
        $label = $day->event_date->format('D j M');
        $secret = $room->password === null ? '' : ' · Password '.$room->password;
        $url = '/manage/register#room';
        $captains = $this->push->send($captainDevices, ['title' => "Room code · {$label}", 'body' => 'Code '.$room->code.$secret.($room->note ? ' · '.$room->note : '').' · Same code for all games that day, including after midnight.', 'url' => $url, 'tag' => 'room-day-'.$day->id, 'sticky' => true]);
        $others = $this->push->send($otherDevices, ['title' => "Room code dropped · {$label}", 'body' => 'The room code has dropped. Your captain will send it to you right away.', 'url' => '/', 'tag' => 'room-day-'.$day->id, 'sticky' => false]);
        $room->forceFill(['notified_at' => now(), 'notified_count' => $captains + $others])->save();

        return ['captains' => $captains, 'others' => $others, 'captain_devices' => $captainDevices->count(), 'other_devices' => $otherDevices->count()];
    }

    /**
     * Captains of the teams registered for this event day. Without registrations (or when asked) every captain.
     *
     * @return list<int>
     */
    public function captainIds(EventDay $day, bool $everyCaptain): array
    {
        $teamIds = DayRegistration::query()->where('event_day_id', $day->id)->pluck('squad_id');
        $squads = $everyCaptain || $teamIds->isEmpty() ? Squad::query()->where('status', 'active') : Squad::query()->whereIn('id', $teamIds);
        $owners = (clone $squads)->whereNotNull('captain_user_id')->pluck('captain_user_id')->map(fn ($id): int => (int) $id);
        $clanIds = (clone $squads)->whereNull('captain_user_id')->pluck('clan_id')->unique()->all();
        $clanCaptains = $clanIds === [] ? collect() : User::query()->whereHas('roleAssignments', fn ($q) => $q->where('role', Role::ClanCaptain->value)->where('scope_type', RoleScope::Clan->value)->whereIn('scope_id', $clanIds))->pluck('id')->map(fn ($id): int => (int) $id);

        return $owners->merge($clanCaptains)->unique()->values()->all();
    }

    /** Can this person read this day's room code? Organizers, and captains of teams registered for that day. */
    public function canRead(User $user, EventDay $day): bool
    {
        $day->loadMissing('event');
        if ($this->registrations->canOverride($user, $day)) {
            return true;
        }

        return in_array($user->id, $this->captainIds($day, false), true) && DayRegistration::query()->where('event_day_id', $day->id)->exists();
    }
}
