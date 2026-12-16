<?php

namespace App\Console\Commands;

use App\Domain\Competition\Intake\IntakeEvaluator;
use Illuminate\Console\Command;

final class EvaluateIntake extends Command
{
    protected $signature = 'intake:evaluate {--limit= : Only replay the first N accepted games} {--json : Print machine-readable output} {--details : List every missed or wrong player}';

    protected $description = 'Replay every accepted scoreboard review through the intake engine and report how often it would have been right unaided';

    public function handle(IntakeEvaluator $evaluator): int
    {
        $report = $evaluator->run($this->option('limit') === null ? null : (int) $this->option('limit'));
        if ($this->option('json')) {
            $this->line((string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }
        $this->table(['Game', 'Teams', 'Place', 'Team kills', 'Players', 'Wrong', 'Uncredited', 'Asked', 'Game found'], array_map(fn (array $g): array => [
            $g['title'], $g['rows_found'].'/'.$g['truth_rows'], $g['placement_ok'].'/'.$g['rows_found'], $g['team_kills_ok'].'/'.$g['rows_found'],
            $g['players_found'].'/'.$g['truth_players'], $g['players_wrong'], $g['players_uncredited'], $g['questions'], $g['game_found'] ? 'yes' : ($g['game_confident'] ? 'WRONG' : 'asks'),
        ], $report['games']));
        if ($this->option('details')) {
            foreach ($report['games'] as $game) {
                foreach ($game['diffs'] as $diff) {
                    $this->line($game['title'].' '.$diff);
                }
            }
        }
        foreach ($report['totals'] as $name => $value) {
            $this->line(str_pad(str_replace('_', ' ', $name), 30).' '.$value);
        }

        return self::SUCCESS;
    }
}
