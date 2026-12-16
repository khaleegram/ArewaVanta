<?php

namespace App\Domain\Competition\Intake;

use App\Models\AssistantEvidence;
use App\Models\AssistantProposal;
use App\Models\CompetitionMatch;
use App\Models\Player;
use Illuminate\Support\Carbon;

/**
 * The golden set: every scoreboard review an organizer accepted is a record of what the right
 * answer was. Replaying the stored reading through the engine and comparing with what was saved
 * measures, per field, how often the engine would have been right without help.
 */
final class IntakeEvaluator
{
    public function __construct(private readonly BuildIntakeDraft $builder, private readonly IntakeSheet $sheets, private readonly GameInference $inference) {}

    /**
     * @return array{games: list<array<string, mixed>>, totals: array<string, float|int>}
     */
    public function run(?int $limit = null): array
    {
        $proposals = AssistantProposal::query()->where('status', 'accepted')->orderBy('created_at')->get()
            ->filter(fn (AssistantProposal $p): bool => ($p->preview['kind'] ?? null) === null && ! empty($p->payload['rows']))
            ->groupBy('match_id')->map(fn ($group) => $group->last())->values();
        if ($limit !== null) {
            $proposals = $proposals->take($limit);
        }
        $games = [];
        foreach ($proposals as $proposal) {
            $game = $this->replay($proposal);
            if ($game !== null) {
                $games[] = $game;
            }
        }

        return ['games' => $games, 'totals' => $this->totals($games)];
    }

    /** @return array<string, mixed>|null */
    private function replay(AssistantProposal $proposal): ?array
    {
        $match = CompetitionMatch::query()->with('day.event')->find($proposal->match_id);
        $evidence = AssistantEvidence::query()->whereIn('id', $proposal->preview['evidence_ids'] ?? [])->whereNotNull('observations')->first();
        if ($match === null || $evidence === null) {
            return null;
        }
        $teams = IntakeReading::teams(array_values(array_filter((array) $evidence->observations, fn ($o): bool => ($o['kind'] ?? null) === 'scoreboard')));
        if ($teams === []) {
            return null;
        }
        $sheet = $this->sheets->forMatch($match, withOwnResults: false);
        $draft = $this->builder->build($teams, $sheet);
        $truth = collect($proposal->payload['rows'])->keyBy('squad_id');

        $rowsFound = $placementOk = $killsOk = $truthRows = $truthPlayers = $playersFound = $killsMatch = 0;
        foreach ($truth as $squadId => $row) {
            $truthRows++;
            $mine = collect($draft['rows'])->firstWhere('squad_id', $squadId);
            if ($mine === null) {
                $truthPlayers += count($row['players'] ?? []);

                continue;
            }
            $rowsFound++;
            $placementOk += ($mine['placement'] === ($row['placement'] ?? null)) ? 1 : 0;
            $killsOk += ($row['team_kills'] ?? null) === null || $mine['team_kills'] === $row['team_kills'] ? 1 : 0;
            $mineById = collect($mine['players'])->filter(fn (array $p): bool => $p['player_id'] !== null)->keyBy(fn (array $p): string => strtolower($p['player_id']));
            foreach ($row['players'] ?? [] as $player) {
                $truthPlayers++;
                $id = isset($player['player_id']) ? strtolower($player['player_id']) : null;
                if ($id !== null && $mineById->has($id)) {
                    $playersFound++;
                    $killsMatch += ($mineById[$id]['kills'] === ($player['kills'] ?? null)) ? 1 : 0;
                } elseif ($id !== null) {
                    $line = collect($mine['players'])->first(fn (array $p): bool => ($p['kills'] ?? null) === ($player['kills'] ?? null) && $p['player_id'] === null);
                    $diffs[] = 'MISSED slot '.$mine['slot'].': saved '.($names[$id] ?? $id).' ('.($player['kills'] ?? '?').' kills); engine read '.($line === null ? 'no matching line' : '“'.$line['printed'].'” as '.$line['status'].($line['candidates'] !== [] ? ' ['.implode(', ', array_column($line['candidates'], 'ign')).']' : '')).'.';
                }
            }
        }
        $wrong = 0;
        $uncredited = 0;
        $diffs = [];
        $everyone = $truth->flatMap(fn (array $r): array => collect($r['players'] ?? [])->pluck('player_id')->filter()->map(fn (string $id): string => strtolower($id))->all())->all();
        $names = Player::query()->whereIn('id', collect($proposal->payload['rows'])->flatMap(fn (array $r): array => collect($r['players'] ?? [])->pluck('player_id')->filter()->all())->all())->pluck('current_ign', 'id')->mapWithKeys(fn ($ign, $id): array => [strtolower($id) => $ign]);
        foreach ($draft['rows'] as $mine) {
            $row = $truth->get($mine['squad_id']);
            $ids = collect($row['players'] ?? [])->pluck('player_id')->filter()->map(fn (string $id): string => strtolower($id))->all();
            foreach ($mine['players'] as $player) {
                if ($row !== null && $player['player_id'] !== null && ! in_array(strtolower($player['player_id']), $ids, true)) {
                    if (! in_array(strtolower($player['player_id']), $everyone, true)) {
                        $uncredited++;
                        $diffs[] = 'UNCREDITED slot '.$mine['slot'].': “'.$player['printed'].'” read as '.$player['ign'].' ('.$player['status'].', '.$player['confidence'].'); no saved team in this game credits him, so the saved results may simply lack him.';

                        continue;
                    }
                    $wrong++;
                    $diffs[] = 'WRONG slot '.$mine['slot'].': “'.$player['printed'].'” read as '.$player['ign'].' ('.$player['status'].', '.$player['confidence'].'); saved team has '.implode(', ', array_map(fn (string $i): string => $names[$i] ?? $i, $ids)).'.';
                }
            }
        }
        $date = Carbon::parse($sheet['date']);
        $games = $this->recentFor($sheet);
        $found = $this->inference->rank(array_map(fn (array $t): array => ['slot' => $t['slot'], 'placement' => $t['placement']], $teams), $games, $date->toDateString());

        return [
            'match_id' => $match->id, 'title' => $sheet['date'].' · game '.$sheet['game'],
            'truth_rows' => $truthRows, 'rows_found' => $rowsFound, 'placement_ok' => $placementOk, 'team_kills_ok' => $killsOk,
            'truth_players' => $truthPlayers, 'players_found' => $playersFound, 'player_kills_ok' => $killsMatch, 'players_wrong' => $wrong, 'players_uncredited' => $uncredited,
            'questions' => $draft['stats']['questions'], 'new' => $draft['stats']['new'], 'draft_rows' => $draft['stats']['teams'],
            'diffs' => $diffs, 'game_found' => $found['chosen'] === $match->id, 'game_confident' => $found['certain'],
        ];
    }

    /**
     * Games as they stood just before this one was entered: earlier games are saved, this one and later ones are empty.
     *
     * @param  array<string, mixed>  $sheet
     * @return list<array<string, mixed>>
     */
    private function recentFor(array $sheet): array
    {
        $games = $this->sheets->recentGames(Carbon::parse($sheet['date']));
        foreach ($games as &$game) {
            if ([$game['date'], $game['game']] >= [$sheet['date'], $sheet['game']]) {
                $game['saved'] = [];
            }
        }

        return $games;
    }

    /**
     * @param  list<array<string, mixed>>  $games
     * @return array<string, float|int>
     */
    private function totals(array $games): array
    {
        $sum = fn (string $key): int => array_sum(array_column($games, $key));
        $rate = fn (int $part, int $whole): float => $whole === 0 ? 0.0 : round(100 * $part / $whole, 1);
        $count = count($games);

        return [
            'games' => $count,
            'teams_found_pct' => $rate($sum('rows_found'), $sum('truth_rows')),
            'placement_pct' => $rate($sum('placement_ok'), $sum('rows_found')),
            'team_kills_pct' => $rate($sum('team_kills_ok'), $sum('rows_found')),
            'players_attributed_pct' => $rate($sum('players_found'), $sum('truth_players')),
            'player_kills_pct' => $rate($sum('player_kills_ok'), $sum('players_found')),
            'wrong_attributions' => $sum('players_wrong'),
            'uncredited_in_saved' => $sum('players_uncredited'),
            'questions_per_game' => $count === 0 ? 0.0 : round($sum('questions') / $count, 2),
            'game_chosen_correctly_pct' => $rate(count(array_filter($games, fn (array $g): bool => $g['game_found'])), $count),
            'game_asked_pct' => $rate(count(array_filter($games, fn (array $g): bool => ! $g['game_confident'])), $count),
        ];
    }
}
