<?php

namespace App\Console\Commands;

use App\Models\CompetitionEvent;
use App\Models\EventSquad;
use App\Models\MatchSquad;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class WipeUpcomingSlots extends Command
{
    protected $signature = 'registration:wipe-upcoming {--apply : Save the change. Without it this only lists what would be cleared.}';

    protected $description = 'Clear permanent slot assignments from upcoming weeks that have no saved results, so teams register day by day.';

    public function handle(): int
    {
        $weeks = CompetitionEvent::query()->whereNull('skipped_at')->whereHas('days', fn ($q) => $q->whereDate('event_date', '>=', now()->toDateString()))
            ->whereDoesntHave('days.matches', fn ($q) => $q->whereNotNull('current_published_revision_id'))->with('days')->get();
        foreach ($weeks as $week) {
            $teams = EventSquad::query()->where('event_id', $week->id)->count();
            $entries = MatchSquad::query()->whereIn('match_id', DB::table('matches')->join('event_days', 'event_days.id', '=', 'matches.event_day_id')->where('event_days.event_id', $week->id)->select('matches.id'))->count();
            $this->line("{$week->title} ({$week->days->min('event_date')?->toDateString()}): {$teams} team slot(s), {$entries} game entr".($entries === 1 ? 'y' : 'ies'));
            if ($this->option('apply')) {
                DB::transaction(function () use ($week): void {
                    MatchSquad::query()->whereIn('match_id', DB::table('matches')->join('event_days', 'event_days.id', '=', 'matches.event_day_id')->where('event_days.event_id', $week->id)->select('matches.id'))->delete();
                    EventSquad::query()->where('event_id', $week->id)->delete();
                });
            }
        }
        $this->info(($this->option('apply') ? 'Cleared. ' : 'Dry run. ').$weeks->count().' week(s).');

        return self::SUCCESS;
    }
}
