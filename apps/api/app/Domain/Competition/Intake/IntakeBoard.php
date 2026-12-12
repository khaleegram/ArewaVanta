<?php

namespace App\Domain\Competition\Intake;

use App\Models\CompetitionEvent;
use App\Models\IntakeDraft;

/** The weekend at a glance: every game, whether it is saved, waiting for review, or empty. */
final class IntakeBoard
{
    /** @return array<string, mixed> */
    public function forEvent(CompetitionEvent $event): array
    {
        $today = now($event->timezone ?: config('app.timezone'))->toDateString();
        $drafts = IntakeDraft::query()->where('event_id', $event->id)->whereIn('status', ['reading', 'ready', 'failed'])->orderByDesc('created_at')->get();
        $days = $event->days()->with(['matches.currentResult.squadResults'])->orderBy('event_date')->get();
        $out = [];
        foreach ($days as $day) {
            $games = [];
            foreach ($day->matches->sortBy('match_index') as $match) {
                $saved = $match->currentResult?->squadResults->filter(fn ($r): bool => $r->placement !== null)->count() ?? 0;
                $draft = $drafts->firstWhere('match_id', $match->id);
                $state = $draft === null ? ($saved > 0 ? 'saved' : ($day->event_date->toDateString() > $today ? 'upcoming' : 'empty'))
                    : ($draft->status === 'reading' ? 'reading' : ($draft->status === 'failed' ? 'failed' : (($draft->draft['stats']['questions'] ?? 0) > 0 ? 'needs_you' : 'ready')));
                $games[] = ['match_id' => $match->id, 'game' => (int) $match->match_index, 'map' => $match->map_label, 'state' => $state, 'saved_teams' => $saved,
                    'draft' => $draft === null ? null : ['id' => $draft->id, 'teams' => $draft->draft['stats']['teams'] ?? null, 'questions' => $draft->draft['stats']['questions'] ?? 0]];
            }
            $out[] = ['date' => $day->event_date->toDateString(), 'label' => $day->label, 'games' => $games];
        }
        $loose = $drafts->filter(fn (IntakeDraft $d): bool => $d->match_id === null)->map(fn (IntakeDraft $d): array => ['id' => $d->id, 'status' => $d->status, 'teams' => $d->draft['stats']['teams'] ?? null])->values()->all();

        return ['event' => ['id' => $event->id, 'title' => $event->title], 'days' => $out, 'unplaced' => $loose, 'today' => $today];
    }
}
