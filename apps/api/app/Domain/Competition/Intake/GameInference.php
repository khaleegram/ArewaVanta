<?php

namespace App\Domain\Competition\Intake;

/**
 * Decides which saved game a scoreboard belongs to, so the organizer rarely has to say. Games on
 * one weekend usually share the same slots, so the slot lineup only rules games out; the real
 * signals are which games are still empty, what comes next in order, whether the reading equals a
 * game that is already saved (a re-send), and how recent the game is. The best game is always
 * proposed; it is "certain" only when evidence beyond the order of play separates it, otherwise
 * the organizer sees it as an assumption they can change in one tap.
 */
final class GameInference
{
    private const SURE = 0.6;

    private const CERTAIN_MARGIN = 0.25;

    /**
     * @param  list<array{slot: ?int, placement: ?int}>  $teams
     * @param  list<array{match_id: string, date: string, game: int, slots: list<int>, saved: array<int, int>}>  $games  saved maps slot => saved placement; empty when the game has no results
     * @return array{chosen: ?string, certain: bool, confidence: float, ranked: list<array<string, mixed>>}
     */
    public function rank(array $teams, array $games, string $today, ?string $hintDate = null, ?int $hintGame = null): array
    {
        $readSlots = array_values(array_filter(array_map(fn (array $t): ?int => $t['slot'], $teams), fn (?int $s): bool => $s !== null));
        $placement = [];
        foreach ($teams as $team) {
            if ($team['slot'] !== null && $team['placement'] !== null) {
                $placement[$team['slot']] = $team['placement'];
            }
        }
        usort($games, fn (array $a, array $b): int => [$a['date'], $a['game']] <=> [$b['date'], $b['game']]);
        $nextEmpty = [];
        foreach ($games as $game) {
            if ($game['date'] <= $today && $game['saved'] === [] && ! isset($nextEmpty[$game['date']])) {
                $nextEmpty[$game['date']] = $game['match_id'];
            }
        }

        $ranked = [];
        foreach ($games as $game) {
            $hinted = $hintDate !== null && $game['date'] === $hintDate && ($hintGame === null || $game['game'] === $hintGame);
            if ($game['date'] > $today && ! $hinted) {
                continue;
            }
            $reasons = [];
            $overlap = array_values(array_intersect($readSlots, $game['slots']));
            $fit = $readSlots === [] ? 0.0 : count($overlap) / count($readSlots);
            $score = 0.35 * $fit;
            $reasons[] = count($overlap).' of '.count($readSlots).' slots are in this game';
            if ($game['saved'] === []) {
                $score += 0.25;
                $reasons[] = 'still empty';
                if (($nextEmpty[$game['date']] ?? null) === $game['match_id']) {
                    $score += 0.2;
                    $reasons[] = 'next empty game of that day';
                }
            } else {
                $shared = array_values(array_filter($overlap, fn (int $slot): bool => isset($placement[$slot], $game['saved'][$slot])));
                $same = count(array_filter($shared, fn (int $slot): bool => $placement[$slot] === $game['saved'][$slot]));
                if ($shared !== [] && $same / count($shared) >= 0.8) {
                    $score += 0.45;
                    $reasons[] = 'placements equal the saved results (a re-send)';
                } else {
                    $score -= 0.3;
                    $reasons[] = 'already has different saved results';
                }
            }
            $age = (int) round((strtotime($today) - strtotime($game['date'])) / 86400);
            $score += $age <= 0 ? 0.1 : ($age === 1 ? 0.05 : max(-0.2, -0.02 * $age));
            if ($hinted) {
                $score += 0.5;
                $reasons[] = 'named by the organizer';
            }
            $ranked[] = ['match_id' => $game['match_id'], 'date' => $game['date'], 'game' => $game['game'], 'score' => round($score, 3), 'reasons' => $reasons];
        }
        usort($ranked, fn (array $a, array $b): int => $b['score'] <=> $a['score']);
        $top = $ranked[0]['score'] ?? 0.0;
        $gap = $top - ($ranked[1]['score'] ?? -1.0);
        $proposed = $ranked !== [] && $top >= self::SURE;

        return ['chosen' => $proposed ? $ranked[0]['match_id'] : null, 'certain' => $proposed && $gap >= self::CERTAIN_MARGIN,
            'confidence' => round(min(1.0, max(0.0, $gap + 0.4)), 2), 'ranked' => array_slice($ranked, 0, 4)];
    }
}
