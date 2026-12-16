<?php

namespace App\Http\Controllers\Api\V1\Manage;

use App\Domain\Competition\Registration\DayRegistrations;
use App\Domain\Competition\Rooms\RoomCodes;
use App\Http\Controllers\Controller;
use App\Models\CompetitionMatch;
use App\Models\MatchRoom;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RoomController extends Controller
{
    public function __construct(private readonly RoomCodes $rooms, private readonly DayRegistrations $registrations) {}

    /** Today's and upcoming games with their room code, for the people allowed to see it. */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $matches = CompetitionMatch::query()->with(['day.event', 'room'])
            ->whereHas('day', fn ($q) => $q->whereDate('event_date', '>=', now('Africa/Lagos')->subDay()->toDateString())->whereDate('event_date', '<=', now('Africa/Lagos')->addDays(3)->toDateString()))
            ->whereHas('day.event', fn ($q) => $q->whereNull('skipped_at')->whereNull('deleted_at'))
            ->get()->sortBy(fn (CompetitionMatch $m): string => $m->day->event_date->toDateString().$m->match_index)->values();
        $items = [];
        foreach ($matches as $match) {
            $organizer = $this->registrations->canOverride($user, $match->day);
            if (! $organizer && ($match->room === null || $match->room->notified_at === null || ! $this->rooms->canRead($user, $match))) {
                continue;
            }
            $items[] = ['match_id' => $match->id, 'date' => $match->day->event_date->toDateString(), 'game' => (int) $match->match_index, 'map' => $match->map_label, 'event' => $match->day->event->title,
                'room' => $match->room === null ? null : ['code' => $match->room->code, 'password' => $match->room->password, 'note' => $match->room->note, 'sent_at' => $match->room->notified_at?->toIso8601String(), 'sent_to' => $match->room->notified_count],
                'can_edit' => $organizer];
        }

        return response()->json(['data' => $items], headers: ['Cache-Control' => 'private, no-store']);
    }

    public function update(Request $request, CompetitionMatch $match): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:64'], 'password' => ['nullable', 'string', 'max:120'], 'note' => ['nullable', 'string', 'max:160'], 'notify' => ['sometimes', 'boolean'], 'every_captain' => ['sometimes', 'boolean']]);
        $room = $this->rooms->save($request->user(), $match, $data);
        $sent = ($data['notify'] ?? true) ? $this->rooms->notify($room, (bool) ($data['every_captain'] ?? false)) : null;

        return response()->json(['data' => ['code' => $room->code, 'sent' => $sent]]);
    }

    public function destroy(Request $request, CompetitionMatch $match): JsonResponse
    {
        $match->loadMissing('day.event');
        abort_unless($this->registrations->canOverride($request->user(), $match->day), 403);
        MatchRoom::query()->where('match_id', $match->id)->delete();

        return response()->json(status: 204);
    }
}
