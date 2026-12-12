<?php

namespace App\Domain\Competition\Intake;

/**
 * Arithmetic and consistency checks on a raw scoreboard reading. They explain where a reading
 * may be wrong; they never reject it.
 */
final class ReadingChecks
{
    /**
     * @param  list<array{slot: ?int, placement: ?int, team_kills: ?int, players: list<array{name: string, kills: ?int}>}>  $teams
     * @return list<array<string, mixed>>
     */
    public function check(array $teams): array
    {
        $issues = [];
        $placements = [];
        $slots = [];
        foreach ($teams as $team) {
            $label = $team['slot'] !== null ? 'Slot '.$team['slot'] : 'A team card';
            if ($team['placement'] !== null) {
                $placements[$team['placement']][] = $label;
            }
            if ($team['slot'] !== null) {
                $slots[$team['slot']] = ($slots[$team['slot']] ?? 0) + 1;
            }
            $visible = array_sum(array_map(fn (array $p): int => $p['kills'] ?? 0, $team['players']));
            if ($team['team_kills'] !== null && $visible > $team['team_kills']) {
                $issues[] = IntakeIssue::make(IntakeIssue::WARNING, 'kills_exceed_total', $label.' lists '.$visible.' player kills but a team total of '.$team['team_kills'].'. The higher number is used.', ['slot' => $team['slot']]);
            }
        }
        foreach ($placements as $placement => $labels) {
            if (count($labels) > 1) {
                $issues[] = IntakeIssue::make(IntakeIssue::WARNING, 'placement_repeated', implode(' and ', $labels).' were both read as '.$placement.'. Check the order.', ['placement' => $placement]);
            }
        }
        foreach ($slots as $slot => $count) {
            if ($count > 1) {
                $issues[] = IntakeIssue::make(IntakeIssue::WARNING, 'slot_repeated', 'Slot '.$slot.' appears on '.$count.' team cards.', ['slot' => $slot]);
            }
        }
        $ranked = array_keys($placements);
        sort($ranked);
        if ($ranked !== [] && $ranked !== range(1, max($ranked))) {
            $missing = array_values(array_diff(range(1, max($ranked)), $ranked));
            $issues[] = IntakeIssue::make(IntakeIssue::INFO, 'placement_gaps', 'No card was read for place '.implode(', ', array_slice($missing, 0, 6)).'. Those teams stay unentered.', ['missing' => $missing]);
        }

        return $issues;
    }
}
