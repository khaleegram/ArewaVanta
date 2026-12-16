<?php

namespace App\Notifications;

use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class RegistrationReminderNotification extends Notification
{
    /** @param  list<string>  $teams */
    public function __construct(public readonly string $dayLabel, public readonly CarbonInterface $closesAt, public readonly array $teams) {}

    /** @return array<int, string> */
    public function via(User $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(User $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("Register your team for {$this->dayLabel}")
            ->line('Slots are picked day by day. These teams are not registered yet: '.implode(', ', $this->teams).'.')
            ->line('Registration closes at '.$this->closesAt->format('g:i A').'.')
            ->action('Pick your slot', rtrim((string) config('app.frontend_url'), '/').'/register');
    }
}
