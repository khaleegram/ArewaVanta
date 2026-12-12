<?php

namespace App\Domain\Competition\Intake;

/**
 * Normalizes whatever the scoreboard reader produced (a fresh extraction or the observations
 * stored with saved evidence) into one team list the engine understands.
 */
final class IntakeReading
{
    /**
     * @param  list<array<string, mixed>>  $rawTeams
     * @return list<array{slot: ?int, placement: ?int, team_kills: ?int, players: list<array{name: string, kills: ?int}>}>
     */
    public static function teams(array $rawTeams): array
    {
        $teams = [];
        foreach ($rawTeams as $raw) {
            if (! is_array($raw)) {
                continue;
            }
            $players = [];
            foreach ((array) ($raw['players'] ?? []) as $player) {
                $name = is_array($player) ? trim((string) ($player['name'] ?? '')) : '';
                if ($name !== '') {
                    $players[] = ['name' => $name, 'kills' => is_int($player['kills'] ?? null) ? $player['kills'] : null];
                }
            }
            $teams[] = [
                'slot' => is_int($raw['team_number'] ?? null) ? $raw['team_number'] : (is_int($raw['slot'] ?? null) ? $raw['slot'] : null),
                'placement' => is_int($raw['placement'] ?? null) ? $raw['placement'] : null,
                'team_kills' => is_int($raw['team_kills'] ?? null) ? $raw['team_kills'] : null,
                'players' => $players,
            ];
        }
        usort($teams, fn (array $a, array $b): int => ($a['placement'] ?? 999) <=> ($b['placement'] ?? 999));

        return $teams;
    }
}
