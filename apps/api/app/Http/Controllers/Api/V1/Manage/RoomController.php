<?php

namespace App\Http\Controllers\Api\V1\Manage;

use App\Domain\Competition\Registration\DayRegistrations;
use App\Domain\Competition\Rooms\RoomCodes;
use App\Http\Controllers\Controller;
use App\Models\DayRoom;
use App\Models\EventDay;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RoomController extends Controller
{
    public function __construct(private readonly RoomCodes $rooms, private readonly DayRegistrations $registrations) {}

    /** Upcoming event days with their single room code, for the people allowed to see it. */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $days = EventDay::query()->with(['event:id,title,slug,timezone', 'matches:id,event_day_id,match_index,map_label', 'room'])
            ->whereDate('event_date', '>=', now('Africa/Lagos')->subDay()->toDateString())
            ->whereDate('event_date', '<=', now('Africa/Lagos')->addDays(10)->toDateString())
            ->whereHas('event', fn ($q) => $q->whereNull('skipped_at')->whereNull('deleted_at'))
            ->orderBy('event_date')->get()
            ->filter(fn (EventDay $day): bool => $day->matches->isNotEmpty())
            ->map(function (EventDay $day) use ($user): ?array {
                $organizer = $this->registrations->canOverride($user, $day);
                $room = $day->room;
                if (! $organizer && ($room === null || $room->notified_at === null || ! $this->rooms->canRead($user, $day))) {
                    return null;
                }
                $timezone = $day->event->timezone ?: 'Africa/Lagos';
                $firstGame = CarbonImmutable::parse($day->event_date->toDateString().' '.config('scrims.first_game_time'), $timezone);
                $games = $day->matches->sortBy('match_index')->map(fn ($match): array => [
                    'index' => (int) $match->match_index, 'map' => $match->map_label,
                    'starts_at' => $firstGame->addMinutes(((int) $match->match_index - 1) * (int) config('scrims.game_interval_minutes'))->toIso8601String(),
                ])->values();

                return [
                    'day_id' => $day->id,
                    'date' => $day->event_date->toDateString(),
                    'label' => $day->label,
                    'event' => $day->event->title,
                    'event_id' => $day->event_id,
                    'timezone' => $timezone,
                    'first_game_at' => $games->first()['starts_at'] ?? $firstGame->toIso8601String(),
                    'last_game_at' => $games->last()['starts_at'] ?? $firstGame->toIso8601String(),
                    'games' => $games,
                    'room' => $room === null ? null : ['code' => $room->code, 'password' => $room->password, 'note' => $room->note, 'sent_at' => $room->notified_at?->toIso8601String(), 'sent_to' => $room->notified_count],
                    'can_edit' => $organizer,
                ];
            })->filter()->values();

        return response()->json(['data' => $days], headers: ['Cache-Control' => 'private, no-store']);
    }

    public function update(Request $request, EventDay $day): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:64'], 'password' => ['nullable', 'string', 'max:120'], 'note' => ['nullable', 'string', 'max:160'], 'notify' => ['sometimes', 'boolean'], 'every_captain' => ['sometimes', 'boolean']]);
        $room = $this->rooms->save($request->user(), $day->load('event'), $data);
        $sent = ($data['notify'] ?? true) ? $this->rooms->notify($room, (bool) ($data['every_captain'] ?? false)) : null;

        return response()->json(['data' => ['code' => $room->code, 'sent' => $sent]]);
    }

    public function destroy(Request $request, EventDay $day): JsonResponse
    {
        $day->loadMissing('event');
        abort_unless($this->registrations->canOverride($request->user(), $day), 403);
        DayRoom::query()->where('event_day_id', $day->id)->delete();

        return response()->json(status: 204);
    }
}
