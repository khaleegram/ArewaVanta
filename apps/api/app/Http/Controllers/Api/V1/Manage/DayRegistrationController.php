<?php

namespace App\Http\Controllers\Api\V1\Manage;

use App\Domain\Competition\Registration\DayRegistrations;
use App\Domain\Competition\Registration\SelfServiceTeams;
use App\Http\Controllers\Controller;
use App\Models\DayRegistration;
use App\Models\EventDay;
use App\Models\Player;
use App\Models\Squad;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DayRegistrationController extends Controller
{
    public function __construct(private readonly DayRegistrations $registrations) {}

    /** Days open for registration, the slot board of each, and the teams this person can register. */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $teams = $this->registrations->teamsFor($user);
        $pools = Player::query()->where('status', 'active')->whereIn('clan_id', $teams->pluck('clan_id')->unique())->orderBy('current_ign')->get(['id', 'clan_id', 'current_ign'])->groupBy('clan_id');
        $days = EventDay::query()->with('event')->whereDate('event_date', '>=', now()->subDay()->toDateString())->whereDate('event_date', '<=', now()->addDays(10)->toDateString())
            ->whereHas('event', fn ($q) => $q->whereNull('skipped_at')->whereNull('deleted_at'))->orderBy('event_date')->get()
            ->filter(fn (EventDay $day): bool => $day->event->visibility === 'public' || $this->registrations->canOverride($user, $day))->values();
        $mine = DayRegistration::query()->with('starters')->whereIn('event_day_id', $days->pluck('id'))->whereIn('squad_id', $teams->pluck('id'))->get()->groupBy('event_day_id');
        $everyTeam = Squad::query()->with('clan:id,name', 'captain:id,name')->where('status', 'active')->orderBy('name')->get();

        return response()->json(['data' => [
            'can_override' => $days->contains(fn (EventDay $day): bool => $this->registrations->canOverride($user, $day)),
            'teams' => $teams->map(fn (Squad $team): array => ['id' => $team->id, 'name' => $team->name, 'clan_id' => $team->clan_id, 'clan' => $team->clan?->name, 'owned' => $team->captain_user_id === $user->id,
                'pool' => $pools->get($team->clan_id, collect())->map(fn ($p): array => ['id' => $p->id, 'ign' => $p->current_ign])->values()->all()])->all(),
            'days' => $days->map(function (EventDay $day) use ($user, $mine, $everyTeam): array {
                $organizer = $this->registrations->canOverride($user, $day);
                $board = $this->registrations->board($day, $organizer);
                $registered = collect($board['slots'])->pluck('registration.squad_id')->filter()->all();

                return $board + [
                    'can_override' => $organizer,
                    'mine' => $mine->get($day->id, collect())->map(fn (DayRegistration $r): array => ['squad_id' => $r->squad_id, 'slot' => $r->slot_number, 'player_ids' => $r->starters->pluck('player_id')->all()])->values()->all(),
                    'unregistered' => $organizer ? $everyTeam->reject(fn (Squad $s): bool => in_array($s->id, $registered, true))->map(fn (Squad $s): array => ['id' => $s->id, 'name' => $s->name, 'clan' => $s->clan?->name, 'owner' => $s->captain?->name])->values()->all() : null,
                ];
            })->all(),
        ]], headers: ['Cache-Control' => 'private, no-store']);
    }

    public function createTeam(Request $request, SelfServiceTeams $teams): JsonResponse
    {
        if (is_string($request->input('name'))) {
            $request->merge(['name' => trim((string) preg_replace('/\s+/u', ' ', $request->input('name')))]);
        }
        $data = $request->validate(['name' => ['bail', 'required', 'string', 'min:2', 'max:60']]);
        $team = $teams->create($request->user(), $data['name']);

        return response()->json(['data' => [
            'id' => $team->id, 'name' => $team->name, 'clan_id' => $team->clan_id, 'clan' => $team->clan?->name,
            'owned' => $team->captain_user_id === $request->user()->id, 'pool' => [],
        ]], 201);
    }

    public function store(Request $request, EventDay $day): JsonResponse
    {
        $data = $request->validate([
            'squad_id' => ['required', 'string', 'exists:squads,id'],
            'slot_number' => ['required', 'integer', 'min:1', 'max:60'],
            'player_ids' => ['present', 'array', 'max:8'],
            'player_ids.*' => ['string', 'distinct'],
            'starter_names' => ['sometimes', 'array', 'max:8'],
            'starter_names.*' => ['nullable', 'string', 'max:100'],
        ]);
        $registration = $this->registrations->save(
            $request->user(),
            $day->load('event'),
            Squad::query()->findOrFail($data['squad_id']),
            (int) $data['slot_number'],
            $data['player_ids'],
            $data['starter_names'] ?? [],
        );

        return response()->json(['data' => ['id' => $registration->id, 'squad_id' => $registration->squad_id, 'slot' => $registration->slot_number, 'player_ids' => $registration->starters->pluck('player_id')->all()]], headers: ['Cache-Control' => 'private, no-store']);
    }

    public function destroy(Request $request, EventDay $day, Squad $squad): JsonResponse
    {
        $this->registrations->cancel($request->user(), $day->load('event'), $squad);

        return response()->json(['data' => ['cancelled' => true]]);
    }

    /** Organizers can move the lock time for one day (for example a late start), or put it back to the default. */
    public function closing(Request $request, EventDay $day): JsonResponse
    {
        $day->load('event');
        abort_unless($this->registrations->canOverride($request->user(), $day), 403);
        $data = $request->validate(['closes_at' => ['present', 'nullable', 'date']]);
        $day->forceFill(['registration_closes_at' => $data['closes_at']])->save();

        return response()->json(['data' => ['closes_at' => $this->registrations->closesAt($day->fresh('event'))->toIso8601String()]]);
    }
}
