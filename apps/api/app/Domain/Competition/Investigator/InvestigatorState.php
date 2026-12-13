<?php

namespace App\Domain\Competition\Investigator;

use Illuminate\Support\Str;

/** Fixes proposed during one answer. They are stored on the chat message and only run when the organizer confirms. */
final class InvestigatorState
{
    /** @var array<string, array{kind: string, params: array<string, mixed>}> */
    public array $actions = [];

    /** @param array<string, mixed> $params */
    public function addAction(string $kind, array $params): string
    {
        $id = (string) Str::ulid();
        $this->actions[$id] = ['kind' => $kind, 'params' => $params];

        return $id;
    }
}
