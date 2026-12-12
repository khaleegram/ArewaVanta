<?php

namespace App\Domain\Competition\Intake;

use App\Domain\Competition\PlayerIdentity;
use App\Domain\Competition\PlayerNameSearch;
use App\Models\CompetitionMatch;
use App\Models\IntakeDraft;
use App\Models\IntakeRuling;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The chat box, demoted to a command bar. The language model only turns a sentence into a short
 * list of typed commands; this class checks every command against the draft and the saved
 * directory, and the draft editor applies them with its own validation and versioning.
 */
final class IntakeCommands
{
    private const MAX_COMMANDS = 12;

    public function __construct(private readonly PlayerIdentity $identity) {}

    /** @return array{ops: list<array<string, mixed>>, reply: string} */
    public function interpret(IntakeDraft $draft, string $text): array
    {
        $key = trim((string) config('services.deepseek.key'));
        abort_if($key === '', 503, 'The assistant is not configured. Add DEEPSEEK_API_KEY to the API environment.');
        try {
            $response = Http::withToken($key)->acceptJson()->connectTimeout(10)->timeout(40)
                ->post(rtrim((string) config('services.deepseek.base_url'), '/').'/chat/completions', [
                    'model' => config('services.deepseek.model'), 'temperature' => 0, 'max_tokens' => 1200, 'thinking' => ['type' => 'disabled'],
                    'response_format' => ['type' => 'json_object'],
                    'messages' => [['role' => 'system', 'content' => $this->prompt()], ['role' => 'user', 'content' => json_encode(['draft' => $this->summary($draft), 'instruction' => $text], JSON_UNESCAPED_UNICODE)]],
                ]);
            $answer = json_decode((string) $response->json('choices.0.message.content'), true);
        } catch (Throwable $exception) {
            Log::warning('Intake command request failed.', ['message' => $exception->getMessage()]);
            abort(503, 'I could not reach the language service just now. Use the buttons, or try again.');
        }
        if (! is_array($answer)) {
            return ['ops' => [], 'reply' => 'I did not understand that. Try something like “NE FAREEDA is BOTPLAYS?” or “slot 13 had 30 kills”.'];
        }
        $problems = [];
        $ops = [];
        foreach (array_slice(array_values((array) ($answer['commands'] ?? [])), 0, self::MAX_COMMANDS) as $command) {
            $op = is_array($command) ? $this->convert($draft, $command, $problems) : null;
            if ($op !== null) {
                $ops[] = $op;
            }
        }
        $reply = $problems !== [] ? implode(' ', array_slice($problems, 0, 2)) : trim((string) ($answer['reply'] ?? ''));

        return ['ops' => $problems !== [] ? [] : $ops, 'reply' => mb_substr($reply !== '' ? $reply : ($ops === [] ? 'Nothing to change.' : 'Done.'), 0, 400)];
    }

    /**
     * @param  array<string, mixed>  $command
     * @param  list<string>  $problems
     * @return array<string, mixed>|null
     */
    private function convert(IntakeDraft $draft, array $command, array &$problems): ?array
    {
        $type = (string) ($command['op'] ?? '');
        $rows = $draft->draft['rows'] ?? [];
        $keyOfSlot = function (mixed $slot) use ($rows, &$problems): ?string {
            foreach ($rows as $row) {
                if ($row['slot'] !== null && (int) $slot === (int) $row['slot']) {
                    return $row['key'];
                }
            }
            $problems[] = 'There is no slot '.(is_scalar($slot) ? $slot : '?').' in this review.';

            return null;
        };
        $printed = function (mixed $name) use ($rows, &$problems): ?string {
            $want = PlayerNameSearch::key((string) $name);
            foreach ($rows as $row) {
                foreach ($row['players'] as $line) {
                    $key = PlayerNameSearch::key($line['printed']);
                    if ($want !== '' && ($key === $want || str_contains($key, $want) || str_contains($want, $key))) {
                        return $line['printed'];
                    }
                }
            }
            $problems[] = 'I could not find “'.(is_scalar($name) ? $name : '?').'” in this review.';

            return null;
        };
        $number = fn (mixed $value): ?int => is_int($value) && $value >= 0 && $value <= 999 ? $value : null;

        switch ($type) {
            case 'link':
                $name = $printed($command['name'] ?? '');
                $found = $this->identity->resolve((string) ($command['player'] ?? ''));
                if ($name === null) {
                    return null;
                }
                if (! in_array($found['status'], [PlayerIdentity::MATCHED, PlayerIdentity::PROBABLE], true)) {
                    $problems[] = 'I could not find one player called “'.($command['player'] ?? '?').'”. Say the exact profile name, or use Someone else.';

                    return null;
                }

                return ['op' => 'link', 'name' => $name, 'player_id' => $found['player_id']];
            case 'create':
            case 'skip':
                $name = $printed($command['name'] ?? '');

                return $name === null ? null : ['op' => $type, 'name' => $name];
            case 'row':
                $key = $keyOfSlot($command['slot'] ?? null);
                $op = ['op' => 'row', 'key' => $key];
                foreach (['placement', 'team_kills'] as $field) {
                    if (array_key_exists($field, $command) && $number($command[$field]) !== null) {
                        $op[$field] = $command[$field];
                    }
                }

                return $key === null || count($op) < 3 ? null : $op;
            case 'kills':
                $key = $keyOfSlot($command['slot'] ?? null);
                $name = $printed($command['name'] ?? '');
                $kills = $number($command['kills'] ?? null);

                return $key === null || $name === null || $kills === null ? null : ['op' => 'kills', 'key' => $key, 'name' => $name, 'kills' => $kills];
            case 'drop':
            case 'restore':
                $key = $keyOfSlot($command['slot'] ?? null);

                return $key === null ? null : ['op' => $type, 'key' => $key];
            case 'penalty':
                $key = $keyOfSlot($command['slot'] ?? null);

                return $key === null || ! is_bool($command['on'] ?? null) ? null : ['op' => 'penalty', 'key' => $key, 'on' => $command['on']];
            case 'ruling':
                return ($command['kind'] ?? '') === IntakeRuling::WRONG_SLOT_ZERO && is_bool($command['active'] ?? null) ? ['op' => 'ruling', 'kind' => IntakeRuling::WRONG_SLOT_ZERO, 'active' => $command['active']] : null;
            case 'set_game':
                $match = CompetitionMatch::query()->whereHas('day', fn ($q) => $q->where('event_id', $draft->event_id)->whereDate('event_date', (string) ($command['date'] ?? '')))
                    ->where('match_index', (int) ($command['game'] ?? 0))->first();
                if ($match === null) {
                    $problems[] = 'I could not find that game in this competition.';

                    return null;
                }

                return ['op' => 'set_game', 'match_id' => $match->id];
            default:
                return null;
        }
    }

    /** @return array<string, mixed> */
    private function summary(IntakeDraft $draft): array
    {
        return [
            'game' => $draft->draft['match'] ?? null,
            'teams' => array_map(fn (array $row): array => [
                'slot' => $row['slot'], 'placement' => $row['placement'], 'team_kills' => $row['team_kills'], 'squad' => $row['squad_name'], 'status' => $row['status'],
                'players' => array_map(fn (array $p): array => ['name' => $p['printed'], 'kills' => $p['kills'], 'status' => $p['status']], $row['players']),
            ], $draft->draft['rows'] ?? []),
        ];
    }

    private function prompt(): string
    {
        return <<<'TXT'
You turn an esports organizer's short instruction into edit commands for a scoreboard review. Reply with JSON only: {"reply": "<one or two short sentences>", "commands": [...]}.

Allowed commands (use exactly these shapes):
- {"op":"link","name":"<printed name in the draft>","player":"<existing player's profile name>"}  — this printed name is that player
- {"op":"create","name":"<printed name>"}  — make a new player profile
- {"op":"skip","name":"<printed name>"}  — leave this name without a profile
- {"op":"row","slot":<number>,"placement":<number>,"team_kills":<number>}  — change numbers for a team (include only what changes)
- {"op":"kills","slot":<number>,"name":"<printed name>","kills":<number>}
- {"op":"drop","slot":<number>} / {"op":"restore","slot":<number>}
- {"op":"penalty","slot":<number>,"on":true|false}  — that team scores 0 points
- {"op":"ruling","kind":"wrong_slot_zero","active":true|false}  — always give 0 points to a team that played in another team's slot
- {"op":"set_game","date":"YYYY-MM-DD","game":<number>}

Rules: only use slots and names that appear in the draft. Never invent numbers. If the instruction is unclear, return no commands and ask ONE short question in "reply". Keep the reply plain and short.
TXT;
    }
}
