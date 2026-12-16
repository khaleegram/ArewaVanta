<?php

return [
    /** Local time (in the competition's timezone) the first game of every scrim day starts. */
    'first_game_time' => env('SCRIMS_FIRST_GAME_TIME', '23:00'),
    /** Minutes between the start of one game and the next. Game 1 is 11:00 PM, game 2 11:30 PM, game 3 12:00 AM. */
    'game_interval_minutes' => (int) env('SCRIMS_GAME_INTERVAL', 30),
    /** Registration for a day locks this many minutes before the first game. */
    'lock_minutes_before' => (int) env('SCRIMS_LOCK_MINUTES', 30),
    /** Slots in a lobby. */
    'slot_capacity' => 25,
    /** Starting players a team registers for a day. Everyone else in the pool counts as a sub. */
    'starters' => 4,
    /** Reminder emails to owners of teams that have not registered for today. Off until switched on. */
    'reminders_enabled' => (bool) env('SCRIMS_REMINDERS', false),
];
