<?php

namespace App\Domain\Competition\Intake;

use App\Domain\Competition\BuildEventStandings;
use App\Domain\Competition\ClanTag;
use App\Domain\Competition\PlayerNameSearch;
use App\Domain\Competition\ResultPermissions;
use App\Domain\Competition\SaveMatchResults;
use App\Models\AuditLog;
use App\Models\Clan;
use App\Models\CompetitionEvent;
use App\Models\CompetitionMatch;
use App\Models\IntakeDraft;
use App\Models\MatchPlayerResult;
use App\Models\Player;
use App\Models\PlayerAlias;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Saves a draft through the same engine as manual results entry. Rows whose slot has no squad in
 * this game cannot be stored yet; they stay on the draft as held and are reported, never lost.
 */
final class PublishIntakeDraft
{
    public function __construct(private readonly SaveMatchResults $save, private readonly ResultPermissions $permissions, private readonly BuildEventStandings $standings) {}

    /** The version of the results currently being edited for a game, as the save engine sees it. */
    public static function lockVersion(CompetitionMatch $match): ?int
    {
        $current = $match->currentResult()->first();
        $legacy = $match->resultRecords()->whereIn('status', ['draft', 'revision_draft', 'submitted'])
            ->where('revision_number', '>', $current?->revision_number ?? 0)->reorder()->orderByDesc('revision_number')->first();

        return ($legacy ?? $current)?->lock_version;
    }

    /** @return array{saved_teams: int, held: list<array<string, mixed>>, created_players: int, lock_version: int} */
    public function handle(User $actor, IntakeDraft $draft): array
    {
        return DB::transaction(function () use ($actor, $draft): array {
            $out = $this->apply($actor, $draft, true);
            $this->learn($out['aliases']);
            AuditLog::query()->create([
                'actor_user_id' => $actor->id, 'action' => 'intake.draft.published', 'entity_type' => 'match', 'entity_id' => $out['match_id'],
                'before_data' => ['rows' => $out['undo']['rows_before']],
                'after_data' => ['draft_id' => $draft->id, 'revision_id' => $out['revision_id'], 'lock_version' => $out['lock_version'], 'teams' => $out['saved_teams'], 'held' => count($out['held']), 'created_player_ids' => $out['undo']['created_player_ids']],
                'reason' => 'Scoreboard screenshots reviewed by the organizer.', 'occurred_at' => now(),
            ]);
            IntakeDraft::query()->whereKey($draft->id)->update(['status' => 'published', 'published_at' => now(), 'undo' => json_encode($out['undo'])]);

            return ['saved_teams' => $out['saved_teams'], 'held' => $out['held'], 'created_players' => count($out['undo']['created_player_ids']), 'lock_version' => $out['lock_version']];
        });
    }

    /** Standings as they would be after saving, computed inside a transaction that is always rolled back.
     * @return array{rows: list<array<string, mixed>>, teams: int}|null
     */
    public function impact(User $actor, IntakeDraft $draft): ?array
    {
        try {
            $match = CompetitionMatch::query()->with('day.event')->findOrFail($draft->match_id);
            $event = $match->day->event;
            $before = $this->standingsMap($event);
            DB::beginTransaction();
            try {
                $this->apply($actor, $draft, false);
                $after = $this->standingsMap($event);
            } finally {
                DB::rollBack();
            }
        } catch (Throwable) {
            return null;
        }
        $changes = [];
        foreach ($after as $squadId => $now) {
            $was = $before[$squadId] ?? null;
            if ($was === null || $was['rank'] !== $now['rank'] || $was['points'] !== $now['points']) {
                $changes[] = ['squad_id' => $squadId, 'clan' => $now['clan'], 'slot' => $now['slot'], 'before_rank' => $was['rank'] ?? null, 'after_rank' => $now['rank'], 'before_points' => $was['points'] ?? '0', 'after_points' => $now['points']];
            }
        }
        usort($changes, fn (array $a, array $b): int => $a['after_rank'] <=> $b['after_rank']);

        return ['rows' => $changes, 'teams' => count($after)];
    }

    /** Puts the game back exactly as it was before this draft was saved, unless someone has edited it since. */
    public function undo(User $actor, IntakeDraft $draft): void
    {
        DB::transaction(function () use ($actor, $draft): void {
            $draft = IntakeDraft::query()->lockForUpdate()->findOrFail($draft->id);
            abort_unless($this->permissions->canManage($actor, CompetitionEvent::query()->findOrFail($draft->event_id)), 403);
            abort_unless($draft->status === 'published' && is_array($draft->undo) && $draft->match_id !== null, 409, 'Only a review you just saved can be undone.');
            $match = CompetitionMatch::query()->findOrFail($draft->match_id);
            $current = self::lockVersion($match);
            abort_unless($current === ($draft->undo['lock_after'] ?? null), 409, 'This game was edited after you saved it, so undoing would overwrite newer changes. Review the game first.');
            $result = $this->save->handle($actor, $match, $draft->undo['rows_before'], checkVersion: true, expectedLockVersion: $current, patchMode: true, notify: false);
            foreach (Player::query()->whereIn('id', $draft->undo['created_player_ids'] ?? [])->get() as $player) {
                if (! MatchPlayerResult::query()->where('player_id', $player->id)->exists() && ! PlayerAlias::query()->where('player_id', $player->id)->exists()) {
                    $player->delete();
                }
            }
            AuditLog::query()->create([
                'actor_user_id' => $actor->id, 'action' => 'intake.draft.undone', 'entity_type' => 'match', 'entity_id' => $match->id,
                'before_data' => ['draft_id' => $draft->id], 'after_data' => ['draft_id' => $draft->id, 'revision_id' => $result->id, 'rows' => $draft->undo['rows_before']],
                'reason' => 'Organizer undid a saved review.', 'occurred_at' => now(),
            ]);
            $draft->forceFill(['status' => 'undone'])->save();
        });
    }

    /** Whether undoing is still safe: nobody has touched the game since the save. */
    public function canUndo(IntakeDraft $draft): bool
    {
        if ($draft->status !== 'published' || ! is_array($draft->undo) || $draft->match_id === null) {
            return false;
        }
        $match = CompetitionMatch::query()->find($draft->match_id);

        return $match !== null && self::lockVersion($match) === ($draft->undo['lock_after'] ?? null);
    }

    /**
     * @return array{saved_teams: int, held: list<array<string, mixed>>, aliases: list<array{0: string, 1: string}>, undo: array<string, mixed>, match_id: string, revision_id: string, lock_version: int}
     */
    private function apply(User $actor, IntakeDraft $draft, bool $notify): array
    {
        $draft = IntakeDraft::query()->lockForUpdate()->findOrFail($draft->id);
        $event = CompetitionEvent::query()->findOrFail($draft->event_id);
        abort_unless($this->permissions->canManage($actor, $event), 403);
        abort_unless($draft->status === 'ready' && $draft->match_id !== null && is_array($draft->draft), 409, 'Choose the game first, then save.');
        $match = CompetitionMatch::query()->findOrFail($draft->match_id);
        $expected = $match->squadEntries()->where('entry_status', 'expected')->pluck('squad_id')->all();

        $tags = Clan::query()->get(['id', 'tag', 'tags'])->flatMap(fn ($clan): array => $clan->tagList())->all();
        $created = [];
        $rows = [];
        $held = [];
        $aliases = [];
        foreach ($draft->draft['rows'] as $row) {
            if ($row['squad_id'] === null || ! in_array($row['squad_id'], $expected, true)) {
                $held[] = ['key' => $row['key'], 'slot' => $row['slot'], 'placement' => $row['placement'], 'team_kills' => $row['team_kills']];

                continue;
            }
            $players = [];
            foreach ($row['players'] as $line) {
                $playerId = $line['player_id'];
                if ($playerId === null && $line['create']) {
                    $playerId = $this->player($line, $tags, $created);
                } elseif ($playerId !== null && in_array($line['status'], ['matched', 'probable'], true)) {
                    $aliases[] = [$playerId, $line['printed']];
                }
                if ($playerId !== null) {
                    $players[] = ['player_id' => $playerId, 'kills' => $line['kills']];
                }
            }
            $payload = ['squad_id' => $row['squad_id'], 'status' => 'present', 'players' => $players,
                'points_override' => $row['penalty'] === null ? null : $row['penalty']['points'], 'penalty_reason' => $row['penalty']['reason'] ?? null];
            if ($row['placement'] !== null) {
                $payload['placement'] = $row['placement'];
            }
            if ($row['team_kills'] !== null) {
                $payload['team_kills'] = $row['team_kills'];
            }
            $rows[] = $payload;
        }
        abort_if($rows === [], 422, 'Nothing in this review can be saved yet. Choose the game or assign the squads first.');

        $before = $this->snapshot($match, array_column($rows, 'squad_id'));
        $base = (int) $draft->base_lock_version;
        $result = $this->save->handle($actor, $match, $rows, checkVersion: true, expectedLockVersion: $base === 0 ? null : $base, patchMode: true, notify: $notify);

        return [
            'saved_teams' => count($rows), 'held' => $held, 'aliases' => $aliases, 'match_id' => $match->id, 'revision_id' => $result->id, 'lock_version' => $result->lock_version,
            'undo' => ['rows_before' => $before, 'created_player_ids' => array_values($created), 'lock_after' => $result->lock_version],
        ];
    }

    /**
     * What each touched squad looked like before the save, in the shape the save engine takes back.
     *
     * @param  list<string>  $squadIds
     * @return list<array<string, mixed>>
     */
    private function snapshot(CompetitionMatch $match, array $squadIds): array
    {
        $current = $match->currentResult()->with('squadResults.playerResults')->first();
        $legacy = $match->resultRecords()->whereIn('status', ['draft', 'revision_draft', 'submitted'])
            ->where('revision_number', '>', $current?->revision_number ?? 0)->with('squadResults.playerResults')->reorder()->orderByDesc('revision_number')->first();
        $previous = ($legacy ?? $current)?->squadResults->keyBy('squad_id') ?? collect();
        $rows = [];
        foreach ($squadIds as $squadId) {
            $was = $previous->get($squadId);
            $rows[] = $was === null ? ['squad_id' => $squadId, 'status' => 'unentered'] : [
                'squad_id' => $squadId, 'status' => $was->participation_status, 'placement' => $was->placement, 'team_kills' => $was->team_kills_override,
                'points_override' => $was->points_override, 'penalty_reason' => $was->penalty_reason,
                'players' => $was->playerResults->map(fn ($p): array => ['player_id' => $p->player_id, 'kills' => $p->kills])->all(),
            ];
        }

        return $rows;
    }

    /** @return array<string, array{rank: int, points: string, clan: string, slot: ?int}> */
    private function standingsMap(CompetitionEvent $event): array
    {
        $map = [];
        foreach ($this->standings->handle($event)['standings'] as $row) {
            $map[$row['squad']['id']] = ['rank' => (int) $row['rank'], 'points' => (string) $row['total_points'], 'clan' => $row['squad']['clan']['name'] ?? $row['squad']['name'], 'slot' => $row['slot_number'] ?? null];
        }

        return $map;
    }

    /**
     * @param  array<string, mixed>  $line
     * @param  list<string>  $tags
     * @param  array<string, string>  $created
     */
    private function player(array $line, array $tags, array &$created): string
    {
        $ign = trim(ClanTag::strip((string) $line['printed'], $tags)) ?: (string) $line['printed'];
        $key = ($line['clan_id'] ?? '').':'.PlayerNameSearch::key($ign);
        if (isset($created[$key])) {
            return $created[$key];
        }
        $existing = Player::query()->where('clan_id', $line['clan_id'])->lockForUpdate()->get()
            ->first(fn (Player $p): bool => PlayerNameSearch::key(ClanTag::strip($p->current_ign, $tags)) === PlayerNameSearch::key($ign));
        $player = $existing ?? Player::query()->create(['clan_id' => $line['clan_id'], 'current_ign' => mb_substr($ign, 0, 100), 'status' => 'active']);

        return $created[$key] = $player->id;
    }

    /** @param  list<array{0: string, 1: string}>  $aliases */
    private function learn(array $aliases): void
    {
        $tags = Clan::query()->get(['id', 'tag', 'tags'])->flatMap(fn ($clan): array => $clan->tagList())->all();
        foreach ($aliases as [$playerId, $printed]) {
            $player = Player::query()->find($playerId);
            $key = PlayerNameSearch::key(ClanTag::strip($printed, $tags));
            if ($player === null || $key === '' || $key === PlayerNameSearch::key($player->current_ign) || mb_strlen($printed) > 100) {
                continue;
            }
            PlayerAlias::query()->firstOrCreate(['player_id' => $player->id, 'alias_key' => $key], ['alias' => $printed, 'source' => 'screenshot']);
        }
    }
}
