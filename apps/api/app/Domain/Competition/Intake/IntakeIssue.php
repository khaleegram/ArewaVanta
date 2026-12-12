<?php

namespace App\Domain\Competition\Intake;

/**
 * One thing worth the organizer's attention. Nothing here ever blocks a save: "needs_you" is a
 * question with a suggested answer, "warning" is something to glance at, "info" is a note.
 */
final class IntakeIssue
{
    public const INFO = 'info';

    public const WARNING = 'warning';

    public const NEEDS_YOU = 'needs_you';

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    public static function make(string $level, string $code, string $text, array $extra = []): array
    {
        return ['level' => $level, 'code' => $code, 'text' => $text, ...$extra];
    }
}
