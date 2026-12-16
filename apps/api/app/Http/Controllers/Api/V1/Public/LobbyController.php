<?php

namespace App\Http\Controllers\Api\V1\Public;

use App\Domain\Competition\Registration\DayRegistrations;
use App\Http\Controllers\Controller;
use App\Models\DayRegistration;
use App\Models\EventDay;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;

/**
 * The next scrim day as the public sees it: when registration locks, when the first game starts,
 * the games and maps, and which team holds which slot. Starting players are not shown here.
 */
class LobbyController extends Controller
{
    public function __invoke(DayRegistrations $registrations): JsonResponse
    {
        $today = now('Africa/Lagos')->toDateString();
        $day = EventDay::query()->with(['event', 'matches' => fn ($q) => $q->orderBy('match_index')])
            ->whereDate('event_date', '>=', $today)
            ->whereHas('event', fn ($q) => $q->where('visibility', 'public')->whereNull('skipped_at'))
            ->orderBy('event_date')->first();
        if ($day === null) {
            return response()->json(['data' => null], headers: ['Cache-Control' => 'public, max-age=30']);
        }
        $timezone = $day->event->timezone ?: 'Africa/Lagos';
        $firstGame = CarbonImmutable::parse($day->event_date->toDateString().' '.config('scrims.first_game_time'), $timezone);
        $taken = DayRegistration::query()->with('squad:id,name,slug')->where('event_day_id', $day->id)->orderBy('slot_number')->get();

        return response()->json(['data' => [
            'day' => ['id' => $day->id, 'date' => $day->event_date->toDateString(), 'is_today' => $day->event_date->toDateString() === $today, 'timezone' => $timezone],
            'event' => ['title' => $day->event->title, 'slug' => $day->event->slug],
            'closes_at' => $registrations->closesAt($day)->toIso8601String(),
            'first_game_at' => $firstGame->toIso8601String(),
            'open' => $registrations->isOpen($day),
            'capacity' => $registrations->capacity($day),
            'registered' => $taken->count(),
            'games' => $day->matches->map(fn ($m): array => ['id' => $m->id, 'index' => (int) $m->match_index, 'starts_at' => $firstGame->addMinutes(((int) $m->match_index - 1) * (int) config('scrims.game_interval_minutes'))->toIso8601String(), 'map' => $m->map_label, 'has_results' => $m->current_published_revision_id !== null])->values(),
            'slots' => $taken->map(fn (DayRegistration $r): array => ['slot' => $r->slot_number, 'team' => $r->squad?->name, 'team_slug' => $r->squad?->slug])->values(),
        ]], headers: ['Cache-Control' => 'public, max-age=30']);
    }
}
