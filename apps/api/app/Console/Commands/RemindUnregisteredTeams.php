<?php

namespace App\Console\Commands;

use App\Domain\Competition\Registration\DayRegistrations;
use App\Models\DayRegistration;
use App\Models\EventDay;
use App\Models\Squad;
use App\Models\User;
use App\Notifications\RegistrationReminderNotification;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class RemindUnregisteredTeams extends Command
{
    protected $signature = 'registration:remind {--apply : Send the emails. Without it this only lists who would be reminded.}';

    protected $description = 'Email the owners of teams that registered recently but have not registered for today yet. Sends at most once per owner per day.';

    public function handle(DayRegistrations $registrations): int
    {
        $apply = $this->option('apply') && (bool) config('scrims.reminders_enabled');
        if ($this->option('apply') && ! $apply) {
            $this->warn('Reminders are switched off (SCRIMS_REMINDERS=false), so nothing was sent.');
        }
        $days = EventDay::query()->with('event')->whereDate('event_date', now('Africa/Lagos')->toDateString())->get()->filter(fn (EventDay $d): bool => $registrations->isOpen($d));
        foreach ($days as $day) {
            $registered = DayRegistration::query()->where('event_day_id', $day->id)->pluck('squad_id')->all();
            $recent = DayRegistration::query()->whereHas('day', fn ($q) => $q->whereDate('event_date', '>=', now()->subDays(14)->toDateString())->whereDate('event_date', '<', $day->event_date->toDateString()))->pluck('squad_id')->unique();
            $due = Squad::query()->where('status', 'active')->whereIn('id', $recent)->whereNotIn('id', $registered)->whereNotNull('captain_user_id')->get()->groupBy('captain_user_id');
            foreach ($due as $userId => $teams) {
                $user = User::query()->find($userId);
                if ($user === null) {
                    continue;
                }
                $this->line($user->email.': '.$teams->pluck('name')->implode(', '));
                $key = 'registration-reminder:'.$day->id.':'.$userId;
                if ($apply && Cache::add($key, true, now()->addDay())) {
                    $user->notify(new RegistrationReminderNotification($day->event_date->format('l j M'), $registrations->closesAt($day), $teams->pluck('name')->all()));
                }
            }
        }

        return self::SUCCESS;
    }
}
