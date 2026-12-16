<?php

namespace App\Domain\Competition\Intake;

use App\Domain\Competition\PlayerIdentity;
use App\Domain\Competition\PlayerNameSearch;

/**
 * Turns a scoreboard reading into an editable draft for one game, deterministically. The draft
 * is always produced: duplicates are merged, unreadable or unknown names are labelled, a slot
 * with no squad is kept as unassigned. Questions are limited to things only the organizer can
 * know, and each carries a suggested answer.
 */
final class BuildIntakeDraft
{
    public function __construct(private readonly PlayerIdentity $identity, private readonly ReadingChecks $checks) {}

    /**
     * @param  list<array{slot: ?int, placement: ?int, team_kills: ?int, players: list<array{name: string, kills: ?int}>}>  $teams
     * @param  array{slots: array<int, array<string, mixed>>, squad_size: int}  $sheet
     * @param  array{links?: array<string, string>, skips?: list<string>, creates?: list<string>, wrong_slot_scores_zero?: bool, penalties?: array<string, bool>}  $options  links maps a name key to the player the organizer said it is; skips lists name keys the organizer wants left unattributed
     * @return array{rows: list<array<string, mixed>>, issues: list<array<string, mixed>>, questions: list<array<string, mixed>>, stats: array<string, int>}
     */
    public function build(array $teams, array $sheet, array $options = []): array
    {
        $links = $options['links'] ?? [];
        $skips = $options['skips'] ?? [];
        $creates = $options['creates'] ?? [];
        $slots = $sheet['slots'];
        $issues = $this->checks->check($teams);

        $resolved = [];
        foreach ($teams as $t => $team) {
            $context = $slots[$team['slot']]['context'] ?? [];
            $clan = $slots[$team['slot']]['clan_id'] ?? null;
            $lines = [];
            foreach ($team['players'] as $player) {
                $lines[] = $this->resolveLine($player['name'], $player['kills'], $context, $clan, $links, $skips, $creates);
            }
            $resolved[$t] = $this->mergeSameTeam($lines, $team['slot'], $issues);
        }
        $resolved = $this->settleAcrossTeams($resolved, $teams, $slots, $issues);

        $rows = [];
        $createNames = [];
        foreach ($teams as $t => $team) {
            $entry = $slots[$team['slot']] ?? null;
            $players = array_values($resolved[$t]);
            $visible = array_sum(array_map(fn (array $p): int => $p['kills'] ?? 0, $players));
            $anyKills = count(array_filter($players, fn (array $p): bool => $p['kills'] !== null)) > 0;
            $total = $team['team_kills'] ?? ($anyKills ? $visible : null);
            if ($team['team_kills'] !== null && $visible > $team['team_kills']) {
                $total = $visible;
            }
            $label = $team['slot'] !== null ? 'Slot '.$team['slot'] : 'A team card';
            $rowIssues = [];
            if ($team['team_kills'] === null && count($players) < $sheet['squad_size']) {
                $rowIssues[] = IntakeIssue::make(IntakeIssue::INFO, 'lower_bound', $label.' shows '.count($players).' of '.$sheet['squad_size'].' players, so its team total is a lower bound.', ['slot' => $team['slot']]);
            }
            $row = [
                'key' => $team['slot'] !== null ? (string) $team['slot'] : 'p'.($team['placement'] ?? 0), 'slot' => $team['slot'], 'squad_id' => $entry['squad_id'] ?? null, 'squad_name' => $entry['name'] ?? null, 'clan' => $entry['clan'] ?? null,
                'status' => $entry === null ? 'unassigned' : 'matched', 'placement' => $team['placement'], 'team_kills' => $total,
                'unattributed_kills' => array_sum(array_map(fn (array $p): int => $p['player_id'] === null && ! $p['create'] ? ($p['kills'] ?? 0) : 0, $players)),
                'players' => $players, 'suggested_squad' => null, 'penalty' => null, 'issues' => [],
            ];
            $guess = $this->squadOfPlayers($players, $slots, $team['slot']);
            if ($entry === null) {
                $row['suggested_squad'] = $guess;
                $text = $team['slot'] === null ? 'A team card has no readable slot number' : 'Slot '.$team['slot'].' has no squad in this game';
                $rowIssues[] = IntakeIssue::make(IntakeIssue::WARNING, 'unassigned_slot', $text.'. Its '.($team['placement'] !== null ? 'placement '.$team['placement'].' and ' : '').'kills are kept as unassigned'.($guess !== null ? '; the players look like '.$guess['name'].' (slot '.$guess['slot'].').' : '.'), ['slot' => $team['slot'], 'suggested' => $guess]);
            } elseif ($guess !== null && $guess['slot'] !== $team['slot'] && $this->noneInContext($players, $entry['context'])) {
                $row['suggested_squad'] = $guess;
                $row['status'] = 'out_of_slot';
                $rowIssues[] = IntakeIssue::make(IntakeIssue::WARNING, 'out_of_slot', $label.' ('.$entry['name'].') was played by people who look like '.$guess['name'].' (slot '.$guess['slot'].').', ['slot' => $team['slot'], 'suggested' => $guess]);
            }
            $penalise = ($options['penalties'] ?? [])[$row['key']] ?? ($row['status'] === 'out_of_slot' && ($options['wrong_slot_scores_zero'] ?? false) === true);
            if ($penalise && $entry !== null) {
                $row['penalty'] = ['points' => 0, 'reason' => 'Played out of its slot'];
            }
            $lineup = $entry['starters'] ?? [];
            if ($lineup !== []) {
                $extra = array_values(array_unique(array_map(fn (array $p): string => (string) ($p['ign'] ?? $p['printed']), array_filter($players, fn (array $p): bool => $p['player_id'] !== null && ! in_array($p['player_id'], $lineup, true)))));
                if ($extra !== []) {
                    $rowIssues[] = IntakeIssue::make(IntakeIssue::INFO, 'not_registered', $label.' ('.$entry['name'].') played '.implode(', ', $extra).', who '.(count($extra) === 1 ? 'was' : 'were').' not in that day\'s registered starters.', ['slot' => $team['slot'], 'players' => $extra]);
                }
            }
            foreach ($players as $player) {
                if ($player['create']) {
                    $createNames[] = $player['printed'];
                }
                $issue = $this->playerIssue($player, $label, $team['slot']);
                if ($issue !== null) {
                    $rowIssues[] = $issue;
                }
            }
            $row['issues'] = $rowIssues;
            $issues = [...$issues, ...$rowIssues];
            $rows[] = $row;
        }
        if ($createNames !== []) {
            $issues[] = IntakeIssue::make(IntakeIssue::INFO, 'new_players', count($createNames).' new player'.(count($createNames) === 1 ? '' : 's').' will be created and marked to check later: '.implode(', ', array_slice($createNames, 0, 8)).(count($createNames) > 8 ? '…' : '').'.', ['names' => $createNames]);
        }
        $questions = array_values(array_filter($issues, fn (array $i): bool => $i['level'] === IntakeIssue::NEEDS_YOU));

        return ['rows' => $rows, 'issues' => $issues, 'questions' => $questions, 'stats' => $this->stats($rows, $questions)];
    }

    /**
     * @param  list<string>  $context
     * @param  array<string, string>  $links
     * @param  list<string>  $skips
     * @param  list<string>  $creates
     * @return array<string, mixed>
     */
    private function resolveLine(string $name, ?int $kills, array $context, ?string $clan, array $links, array $skips, array $creates = []): array
    {
        $line = ['printed' => $name, 'kills' => $kills, 'player_id' => null, 'ign' => null, 'status' => 'unattributed', 'create' => false, 'guest' => false, 'clan_id' => $clan, 'confidence' => 0.0, 'reason' => '', 'candidates' => [], 'merged' => []];
        $key = PlayerNameSearch::key($name);
        if (strlen($key) < 2) {
            return [...$line, 'status' => 'unreadable', 'reason' => 'The name could not be read reliably.'];
        }
        if (in_array($key, $skips, true)) {
            return [...$line, 'status' => 'skipped', 'reason' => 'Left unattributed on purpose.'];
        }
        if (isset($links[$key])) {
            return [...$line, 'player_id' => $links[$key], 'status' => 'linked', 'confidence' => 1.0, 'reason' => 'You said this name is that player.'];
        }
        $found = $this->identity->resolve($name, $clan, $context);
        $line = [...$line, 'confidence' => $found['confidence'], 'reason' => $found['reason'], 'candidates' => array_slice($found['candidates'], 0, 3)];
        if (in_array($found['status'], [PlayerIdentity::MATCHED, PlayerIdentity::PROBABLE], true)) {
            return [...$line, 'player_id' => $found['player_id'], 'ign' => $found['ign'], 'status' => $found['status'], 'guest' => $clan !== null && $found['clan_id'] !== null && $found['clan_id'] !== $clan];
        }
        if ($found['status'] === PlayerIdentity::NEW) {
            return [...$line, 'status' => 'new', 'create' => true, 'ign' => $name, 'clan_id' => $found['clan_id']];
        }

        if (in_array($key, $creates, true)) {
            return [...$line, 'status' => 'new', 'create' => true, 'ign' => $name, 'clan_id' => $found['clan_id'] ?? $clan];
        }

        return [...$line, 'status' => 'ambiguous'];
    }

    /**
     * One real player on two lines of the same team is one person with two names: add the kills.
     *
     * @param  list<array<string, mixed>>  $lines
     * @param  list<array<string, mixed>>  $issues
     * @return list<array<string, mixed>>
     */
    private function mergeSameTeam(array $lines, ?int $slot, array &$issues): array
    {
        $kept = [];
        foreach ($lines as $line) {
            $at = null;
            foreach ($kept as $position => $other) {
                if ($line['player_id'] !== null && $other['player_id'] === $line['player_id']) {
                    $at = $position;
                }
            }
            if ($at === null) {
                $kept[] = $line;

                continue;
            }
            $kept[$at]['kills'] = ($kept[$at]['kills'] === null && $line['kills'] === null) ? null : ($kept[$at]['kills'] ?? 0) + ($line['kills'] ?? 0);
            $kept[$at]['merged'][] = $line['printed'];
            $issues[] = IntakeIssue::make(IntakeIssue::INFO, 'merged_lines', '“'.$line['printed'].'” and “'.$kept[$at]['printed'].'” are the same player'.($slot !== null ? ' in slot '.$slot : '').', so their kills are added together.', ['slot' => $slot]);
        }

        return $kept;
    }

    /**
     * A player cannot be on two teams in one game. The team that already knows him keeps him; the
     * other line is re-read without him, and becomes unattributed if nothing else fits.
     *
     * @param  array<int, list<array<string, mixed>>>  $resolved
     * @param  list<array<string, mixed>>  $teams
     * @param  array<int, array<string, mixed>>  $slots
     * @param  list<array<string, mixed>>  $issues
     * @return array<int, list<array<string, mixed>>>
     */
    private function settleAcrossTeams(array $resolved, array $teams, array $slots, array &$issues): array
    {
        $where = [];
        foreach ($resolved as $t => $lines) {
            foreach ($lines as $i => $line) {
                if ($line['player_id'] !== null) {
                    $where[$line['player_id']][] = [$t, $i];
                }
            }
        }
        foreach ($where as $playerId => $places) {
            if (count($places) < 2) {
                continue;
            }
            usort($places, function (array $a, array $b) use ($resolved, $teams, $slots, $playerId): int {
                $score = fn (array $place): float => (in_array($playerId, $slots[$teams[$place[0]]['slot']]['context'] ?? [], true) ? 10 : 0) + $resolved[$place[0]][$place[1]]['confidence'];

                return $score($b) <=> $score($a);
            });
            $winner = array_shift($places);
            foreach ($places as [$t, $i]) {
                $line = $resolved[$t][$i];
                $slot = $teams[$t]['slot'];
                $again = $this->identity->resolve($line['printed'], $slots[$slot]['clan_id'] ?? null, $slots[$slot]['context'] ?? [], [$playerId]);
                $usable = in_array($again['status'], [PlayerIdentity::MATCHED, PlayerIdentity::PROBABLE], true);
                $resolved[$t][$i] = [...$line, 'player_id' => $usable ? $again['player_id'] : null, 'ign' => $usable ? $again['ign'] : null, 'status' => $usable ? $again['status'] : 'unattributed',
                    'create' => false, 'reason' => 'Also looked like a player already on slot '.($teams[$winner[0]]['slot'] ?? '?').'.'];
                $issues[] = IntakeIssue::make(IntakeIssue::WARNING, 'player_in_two_slots', '“'.$line['printed'].'” (slot '.($slot ?? '?').') looks like '.($resolved[$winner[0]][$winner[1]]['ign'] ?? 'a player').' who is on slot '.($teams[$winner[0]]['slot'] ?? '?').'. Kept there; this line is left unattributed.', ['slot' => $slot]);
            }
        }

        return $resolved;
    }

    /**
     * @param  array<string, mixed>  $player
     * @return array<string, mixed>|null
     */
    private function playerIssue(array $player, string $label, ?int $slot): ?array
    {
        $kills = $player['kills'];
        if ($player['status'] === 'ambiguous' && ($kills ?? 0) > 0) {
            $options = array_map(fn (array $c): string => $c['ign'], array_slice($player['candidates'], 0, 3));

            return IntakeIssue::make(IntakeIssue::NEEDS_YOU, 'who_is', 'Who is “'.$player['printed'].'” ('.$label.', '.$kills.' kills)?'.($options !== [] ? ' Could be '.implode(', ', $options).'.' : ''), ['slot' => $slot, 'name' => $player['printed'], 'candidates' => $player['candidates']]);
        }
        if ($player['status'] === 'unreadable' && ($kills ?? 0) > 0) {
            return IntakeIssue::make(IntakeIssue::WARNING, 'unreadable_name', 'A name in '.$label.' could not be read ('.$kills.' kills). They stay in the team total.', ['slot' => $slot, 'name' => $player['printed']]);
        }
        if ($player['status'] === 'probable') {
            return IntakeIssue::make(IntakeIssue::INFO, 'read_as', '“'.$player['printed'].'” ('.$label.') was read as '.$player['ign'].'.', ['slot' => $slot, 'name' => $player['printed'], 'player_id' => $player['player_id']]);
        }

        return null;
    }

    /**
     * The slot whose known players overlap most with these players, if clearly one.
     *
     * @param  list<array<string, mixed>>  $players
     * @param  array<int, array<string, mixed>>  $slots
     * @return array{slot: int, squad_id: string, name: string}|null
     */
    private function squadOfPlayers(array $players, array $slots, ?int $ownSlot): ?array
    {
        $ids = array_values(array_filter(array_map(fn (array $p): ?string => $p['player_id'], $players)));
        if ($ids === []) {
            return null;
        }
        $best = null;
        $bestCount = 0;
        $second = 0;
        foreach ($slots as $slot => $entry) {
            $count = count(array_intersect($ids, $entry['context']));
            if ($count > $bestCount) {
                $second = $bestCount;
                $bestCount = $count;
                $best = $slot;
            } elseif ($count > $second) {
                $second = $count;
            }
        }
        if ($best === null || $bestCount < min(2, count($ids)) || $bestCount === $second) {
            return null;
        }

        return ['slot' => (int) $best, 'squad_id' => $slots[$best]['squad_id'], 'name' => $slots[$best]['name']];
    }

    /**
     * @param  list<array<string, mixed>>  $players
     * @param  list<string>  $context
     */
    private function noneInContext(array $players, array $context): bool
    {
        $ids = array_values(array_filter(array_map(fn (array $p): ?string => $p['player_id'], $players)));

        return count($ids) >= min(2, max(1, count($players))) && array_intersect($ids, $context) === [];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  list<array<string, mixed>>  $questions
     * @return array<string, int>
     */
    private function stats(array $rows, array $questions): array
    {
        $players = array_merge(...array_map(fn (array $r): array => $r['players'], $rows ?: [['players' => []]]));
        $count = fn (string $status): int => count(array_filter($players, fn (array $p): bool => $p['status'] === $status));

        return ['teams' => count($rows), 'players' => count($players), 'matched' => $count('matched') + $count('linked'), 'probable' => $count('probable'), 'new' => $count('new'),
            'unattributed' => count(array_filter($players, fn (array $p): bool => $p['player_id'] === null && ! $p['create'])), 'questions' => count($questions)];
    }
}
