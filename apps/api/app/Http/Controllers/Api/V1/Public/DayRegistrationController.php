<?php

namespace App\Http\Controllers\Api\V1\Public;

use App\Domain\Competition\Registration\DayRegistrations;
use App\Http\Controllers\Controller;
use App\Models\EventDay;
use Illuminate\Http\JsonResponse;

final class DayRegistrationController extends Controller
{
    public function __construct(private readonly DayRegistrations $registrations) {}

    /** Public slot board for the next open days. Team names only; starter names stay private. */
    public function index(): JsonResponse
    {
        $days = EventDay::query()->with('event')
            ->whereDate('event_date', '>=', now()->subDay()->toDateString())
            ->whereDate('event_date', '<=', now()->addDays(10)->toDateString())
            ->whereHas('event', fn ($query) => $query->where('visibility', 'public')->whereNull('skipped_at')->whereNull('deleted_at'))
            ->orderBy('event_date')->get();

        return response()->json(['data' => [
            'can_override' => false,
            'teams' => [],
            'pool' => [],
            'days' => $days->map(fn (EventDay $day): array => $this->registrations->board($day, false) + [
                'can_override' => false,
                'mine' => [],
                'unregistered' => null,
            ])->all(),
        ]], headers: ['Cache-Control' => 'private, no-store']);
    }
}
