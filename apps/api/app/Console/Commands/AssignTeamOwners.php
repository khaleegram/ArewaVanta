<?php

namespace App\Console\Commands;

use App\Domain\Directory\TeamOwnership;
use Illuminate\Console\Command;

class AssignTeamOwners extends Command
{
    protected $signature = 'teams:assign-owners {--apply : Save the changes. Without it this only shows what would change.}';

    protected $description = 'Replace admin-owned or ownerless teams with the single captain of their clan; list the ones that need a choice.';

    public function handle(TeamOwnership $ownership): int
    {
        $report = $ownership->reassignAdminOwned((bool) $this->option('apply'));
        foreach ($report as $row) {
            $this->line(sprintf('%-40s %s → %s  [%s]%s', $row['team'], $row['from'] ?? 'nobody', $row['to'] ?? '—', $row['status'], $row['candidates'] !== [] && $row['to'] === null ? ' candidates: '.implode(',', $row['candidates']) : ''));
        }
        $this->info(($this->option('apply') ? 'Applied. ' : 'Dry run. ').count($report).' team(s) listed.');

        return self::SUCCESS;
    }
}
