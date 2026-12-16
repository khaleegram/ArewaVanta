<?php

namespace App\Domain\Competition\Investigator;

use App\Domain\Competition\BuildEventStandings;
use App\Domain\Competition\PlayerNameSearch;
use App\Models\AuditLog;
use App\Models\CompetitionEvent;
use App\Models\DayRegistration;
use App\Models\EventDay;
use App\Models\Player;
use App\Models\PlayerAlias;
use App\Models\Squad;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The read-only questions the investigator can ask the database. Every tool returns compact data for the
 * model and, where a table helps, a ready-made card the chat shows to the organizer. Nothing here writes.
 */
final class InvestigatorTools
{
    private const ROW_LIMIT = 60;

    public function __construct(private readonly BuildEventStandings $standings) {}

    /** @return list<array<string, mixed>> */
    public static function definitions(): array
    {
        $fn = static fn (string $name, string $description, array $properties, array $required = []): array => [
            'type' => 'function',
            'function' => ['name' => $name, 'description' => $description, 'parameters' => ['type' => 'object', 'properties' => $properties ?: new \stdClass, 'required' => $required]],
        ];
        $str = static fn (string $d): array => ['type' => 'string', 'description' => $d];

        return [
            $fn('find_players', 'Search every player profile by name or alias (fuzzy, tolerant of clan tags and odd characters). Use first whenever a person is named.', ['query' => $str('The name as the organizer typed it')], ['query']),
            $fn('player_report', 'Everything recorded for one player: each published game with his kills, his squad and the team total, games his squad played without him, the aliases on the profile, and look-alike profiles that might be the same person.', ['player_id' => $str('Player id'), 'event_id' => $str('Optional competition id to limit the games')], ['player_id']),
            $fn('find_squads', 'Search squads and clans by name, tag or number.', ['query' => $str('Squad or clan name, tag, or e.g. "alpha four 3"')], ['query']),
            $fn('squad_report', 'Every game one squad played: date, game, placement, team kills, points, the players credited, and the kills no player was credited with. Also lists scheduled games with no result.', ['squad_id' => $str('Squad id'), 'event_id' => $str('Optional competition id')], ['squad_id']),
            $fn('match_report', 'One whole game: every team that was recorded with placement, kills, points and players.', ['date' => $str('YYYY-MM-DD'), 'game' => ['type' => 'integer', 'description' => 'Game number that day'], 'event_id' => $str('Optional competition id')], ['date', 'game']),
            $fn('standings', 'The current standings of a competition.', ['event_id' => $str('Optional competition id'), 'limit' => ['type' => 'integer', 'description' => 'How many rows, default 15']]),
            $fn('history', 'Who saved or changed results for a game, and when (revisions and audit log). Use to trace how a number got there.', ['match_id' => $str('Match id from another report')], ['match_id']),
            $fn('registration_report', 'Daily registration. With a date: which teams registered that day, their slot and starting four, and which active teams did not register. With a squad_id: that team’s last registration days, the slot and starters it picked, and no-shows (registered but no result saved for it that day).', ['date' => $str('YYYY-MM-DD, for a day report'), 'squad_id' => $str('Squad id, for one team’s history')]),
            $fn('propose_action', 'Propose a fix for the organizer to confirm with one tap. Never claims it was done. Kinds: merge_players {source_id,target_id} merges a duplicate profile into the real one; add_alias {player_id,alias} makes a printed name always mean that player.', ['kind' => ['type' => 'string', 'enum' => ['merge_players', 'add_alias']], 'source_id' => $str('merge_players: the duplicate profile'), 'target_id' => $str('merge_players: the profile to keep'), 'player_id' => $str('add_alias: the player'), 'alias' => $str('add_alias: the printed name'), 'summary' => $str('One sentence the organizer reads before confirming')], ['kind', 'summary']),
        ];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array{data: mixed, card: array<string, mixed>|null, label: string}
     */
    public function run(string $name, array $args, ?string $eventId, InvestigatorState $state): array
    {
        $eventId = isset($args['event_id']) && is_string($args['event_id']) && $args['event_id'] !== '' ? $args['event_id'] : $eventId;

        return match ($name) {
            'find_players' => $this->findPlayers((string) ($args['query'] ?? '')),
            'player_report' => $this->playerReport((string) ($args['player_id'] ?? ''), $eventId),
            'find_squads' => $this->findSquads((string) ($args['query'] ?? '')),
            'squad_report' => $this->squadReport((string) ($args['squad_id'] ?? ''), $eventId),
            'match_report' => $this->matchReport((string) ($args['date'] ?? ''), (int) ($args['game'] ?? 0), $eventId),
            'standings' => $this->standingsFor($eventId, (int) ($args['limit'] ?? 15)),
            'history' => $this->history((string) ($args['match_id'] ?? '')),
            'registration_report' => $this->registrationReport((string) ($args['date'] ?? ''), (string) ($args['squad_id'] ?? '')),
            'propose_action' => $this->propose($args, $state),
            default => ['data' => ['error' => 'Unknown tool.'], 'card' => null, 'label' => 'Unknown step'],
        };
    }

    /** @return array{data: mixed, card: array<string, mixed>|null, label: string} */
    private function findPlayers(string $query): array
    {
        $query = trim($query);
        if ($query === '') {
            return ['data' => ['error' => 'Give a name to search for.'], 'card' => null, 'label' => 'Search'];
        }
        $key = PlayerNameSearch::key($query);
        $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], mb_strtolower($query)).'%';
        $ids = Player::query()->whereRaw('lower(current_ign) like ?', [$like])
            ->orWhereIn('id', PlayerAlias::query()->whereRaw('lower(alias) like ?', [$like])->select('player_id'))
            ->limit(30)->pluck('id')->all();
        $scored = [];
        foreach (Player::query()->select(['id', 'current_ign'])->get() as $player) {
            $score = max(PlayerNameSearch::similarity($player->current_ign, $query), $key !== '' && str_contains(PlayerNameSearch::key($player->current_ign), $key) ? .9 : 0);
            if ($score >= .62 || in_array($player->id, $ids, true)) {
                $scored[$player->id] = max($score, in_array($player->id, $ids, true) ? .9 : 0);
            }
        }
        foreach (PlayerAlias::query()->select(['player_id', 'alias'])->get() as $alias) {
            $score = max(PlayerNameSearch::similarity($alias->alias, $query), $key !== '' && str_contains(PlayerNameSearch::key($alias->alias), $key) ? .9 : 0);
            if ($score >= .7) {
                $scored[$alias->player_id] = max($scored[$alias->player_id] ?? 0, $score);
            }
        }
        arsort($scored);
        $players = Player::query()->with(['clan:id,name,tag'])->whereIn('id', array_slice(array_keys($scored), 0, 8))->get()->keyBy('id');
        $stats = $this->playerTotals($players->keys()->all());
        $rows = [];
        foreach (array_slice(array_keys($scored), 0, 8) as $id) {
            $player = $players[$id] ?? null;
            if ($player === null) {
                continue;
            }
            $rows[] = ['id' => $id, 'ign' => $player->current_ign, 'clan' => $player->clan?->name, 'games' => $stats[$id]['games'] ?? 0, 'kills' => $stats[$id]['kills'] ?? 0, 'aliases' => PlayerAlias::query()->where('player_id', $id)->limit(6)->pluck('alias')->all(), 'match' => round($scored[$id], 2)];
        }

        return ['data' => ['players' => $rows], 'label' => "Looked for “{$query}”", 'card' => $rows === [] ? null : [
            'type' => 'table', 'title' => "Players matching “{$query}”", 'columns' => ['Player', 'Clan', 'Games', 'Kills'],
            'rows' => array_map(fn (array $r): array => [$r['ign'], $r['clan'] ?? '—', $r['games'], $r['kills']], $rows), 'notes' => [],
        ]];
    }

    /** @return array{data: mixed, card: array<string, mixed>|null, label: string} */
    private function playerReport(string $playerId, ?string $eventId): array
    {
        $player = Player::query()->with('clan:id,name,tag')->find($playerId);
        if ($player === null) {
            return ['data' => ['error' => 'No player with that id. Use find_players first.'], 'card' => null, 'label' => 'Player'];
        }
        $rows = $this->published($eventId)->where('player_results.player_id', $player->id)
            ->select(['events.title as event', 'event_days.event_date as date', 'matches.match_index as game', 'matches.id as match_id', 'player_results.kills', 'player_results.ign_snapshot as printed', 'squads.id as squad_id', 'squads.name as squad', 'clans.name as clan', 'squad_results.placement', 'squad_results.team_kills'])
            ->orderBy('event_days.event_date')->orderBy('matches.match_index')->get();
        $recorded = $rows->whereNotNull('kills');
        $squadIds = $rows->pluck('squad_id')->unique()->values()->all();
        $playedMatches = $rows->pluck('match_id')->all();
        $without = $squadIds === [] ? collect() : $this->published($eventId)
            ->whereIn('squad_results.squad_id', $squadIds)->whereNotIn('matches.id', $playedMatches)->groupBy('matches.id', 'event_days.event_date', 'matches.match_index', 'squads.name', 'squad_results.team_kills', 'squad_results.placement')
            ->select(['event_days.event_date as date', 'matches.match_index as game', 'squads.name as squad', 'squad_results.placement', 'squad_results.team_kills'])->orderBy('event_days.event_date')->orderBy('matches.match_index')->get();
        $without = $without->unique(fn ($r): string => $r->date.$r->game.$r->squad)->values();
        $twins = [];
        foreach (Player::query()->where('id', '!=', $player->id)->select(['id', 'current_ign'])->get() as $other) {
            $score = PlayerNameSearch::similarity($other->current_ign, $player->current_ign);
            if ($score >= .72) {
                $twins[$other->id] = $score;
            }
        }
        arsort($twins);
        $twinStats = $this->playerTotals(array_slice(array_keys($twins), 0, 5));
        $twinNames = Player::query()->whereIn('id', array_keys($twinStats))->pluck('current_ign', 'id');
        $lookalikes = array_values(array_map(fn (string $id): array => ['id' => $id, 'ign' => $twinNames[$id] ?? '?', 'games' => $twinStats[$id]['games'], 'kills' => $twinStats[$id]['kills']], array_keys($twinStats)));
        $aliases = PlayerAlias::query()->where('player_id', $player->id)->get(['alias', 'source'])->map(fn ($a): string => $a->alias.($a->source === 'screenshot' ? ' (learned)' : ''))->all();
        $total = (int) $recorded->sum('kills');
        $gapRows = $rows->filter(fn ($r): bool => $r->kills === null)->count();
        $data = [
            'player' => ['id' => $player->id, 'ign' => $player->current_ign, 'clan' => $player->clan?->name, 'aliases' => $aliases],
            'games_with_him' => $rows->count(), 'total_kills' => $total, 'games_with_unknown_kills' => $gapRows,
            'games' => $rows->take(self::ROW_LIMIT)->map(fn ($r): array => ['date' => $r->date, 'game' => $r->game, 'match_id' => $r->match_id, 'kills' => $r->kills, 'printed_as' => $r->printed, 'squad' => $r->squad, 'placement' => $r->placement, 'team_kills' => $r->team_kills])->all(),
            'squad_games_without_him' => $without->take(25)->map(fn ($r): array => ['date' => $r->date, 'game' => $r->game, 'squad' => $r->squad, 'placement' => $r->placement, 'team_kills' => $r->team_kills])->all(),
            'lookalike_profiles' => $lookalikes,
        ];
        $notes = [];
        if ($gapRows > 0) {
            $notes[] = "{$gapRows} game(s) have no kills recorded for him.";
        }
        if ($without->isNotEmpty()) {
            $notes[] = "His squad played {$without->count()} game(s) where he has no entry.";
        }
        foreach ($lookalikes as $l) {
            $notes[] = "Look-alike profile: {$l['ign']} ({$l['games']} games, {$l['kills']} kills).";
        }

        return ['data' => $data, 'label' => "Opened {$player->current_ign}’s games", 'card' => [
            'type' => 'table', 'title' => "{$player->current_ign} · {$total} kills in {$rows->count()} games", 'columns' => ['Game', 'Squad', 'Place', 'Kills', 'Team'],
            'rows' => $rows->take(self::ROW_LIMIT)->map(fn ($r): array => [$this->when($r->date, $r->game), $r->squad, $r->placement === null ? '—' : $r->placement, $r->kills ?? '?', $r->team_kills ?? '?'])->all(), 'notes' => $notes,
        ]];
    }

    /** @return array{data: mixed, card: array<string, mixed>|null, label: string} */
    private function findSquads(string $query): array
    {
        $query = trim($query);
        $like = '%'.mb_strtolower($query).'%';
        $squads = Squad::query()->with('clan:id,name,tag')->where(function ($q) use ($like): void {
            $q->whereRaw('lower(name) like ?', [$like])->orWhereRaw('lower(tag) like ?', [$like])->orWhereHas('clan', fn ($c) => $c->whereRaw('lower(name) like ?', [$like])->orWhereRaw('lower(tag) like ?', [$like]));
        })->limit(12)->get();
        if ($squads->isEmpty() && preg_match('/^(.*?)[\s#]*(\d+)$/', $query, $m) === 1) {
            $squads = Squad::query()->with('clan:id,name,tag')->where('squad_number', (int) $m[2])->whereHas('clan', fn ($c) => $c->whereRaw('lower(name) like ?', ['%'.mb_strtolower(trim($m[1])).'%']))->limit(12)->get();
        }
        $rows = $squads->map(fn (Squad $s): array => ['id' => $s->id, 'name' => $s->name, 'clan' => $s->clan?->name, 'number' => $s->squad_number])->all();

        return ['data' => ['squads' => $rows], 'label' => "Looked for team “{$query}”", 'card' => null];
    }

    /** @return array{data: mixed, card: array<string, mixed>|null, label: string} */
    private function squadReport(string $squadId, ?string $eventId): array
    {
        $squad = Squad::query()->with('clan:id,name')->find($squadId);
        if ($squad === null) {
            return ['data' => ['error' => 'No squad with that id. Use find_squads first.'], 'card' => null, 'label' => 'Team'];
        }
        $results = $this->publishedSquads($eventId)->where('squad_results.squad_id', $squad->id)
            ->select(['squad_results.id as sr_id', 'squad_results.revision_id', 'events.title as event', 'event_days.event_date as date', 'matches.match_index as game', 'matches.id as match_id', 'squad_results.placement', 'squad_results.team_kills', 'squad_results.total_points', 'squad_results.participation_status as status'])
            ->orderBy('event_days.event_date')->orderBy('matches.match_index')->get();
        $players = DB::table('revision_player_results')->whereIn('match_squad_result_id', $results->pluck('sr_id'))->orderByDesc('kills')->get(['match_squad_result_id', 'ign_snapshot', 'kills', 'player_id'])->groupBy('match_squad_result_id');
        $games = [];
        $cardRows = [];
        $notes = [];
        foreach ($results as $r) {
            $list = $players->get($r->sr_id, collect());
            $credited = (int) $list->sum('kills');
            $gap = max(0, (int) ($r->team_kills ?? 0) - $credited);
            $games[] = ['date' => $r->date, 'game' => $r->game, 'match_id' => $r->match_id, 'status' => $r->status, 'placement' => $r->placement, 'team_kills' => $r->team_kills, 'points' => $this->num($r->total_points), 'players' => $list->map(fn ($p): array => ['ign' => $p->ign_snapshot, 'kills' => $p->kills, 'player_id' => $p->player_id])->all(), 'kills_without_a_player' => $gap];
            $cardRows[] = [$this->when($r->date, $r->game), $r->status === 'present' ? ($r->placement ?? '—') : $r->status, $r->team_kills ?? '?', $this->num($r->total_points), $list->count() === 0 ? 'no players recorded' : $list->map(fn ($p): string => $p->ign_snapshot.' '.($p->kills ?? '?'))->implode(', ')];
            if ($gap > 0 && $r->status === 'present') {
                $notes[] = $this->when($r->date, $r->game).": {$gap} team kill(s) are not credited to any player.";
            }
        }
        $scheduled = DB::table('match_squads')->join('matches', 'matches.id', '=', 'match_squads.match_id')->join('event_days', 'event_days.id', '=', 'matches.event_day_id')->where('match_squads.squad_id', $squad->id)->whereNull('matches.deleted_at')
            ->when($eventId, fn ($q) => $q->where('event_days.event_id', $eventId))->whereNotIn('matches.id', $results->pluck('match_id'))->orderBy('event_days.event_date')->orderBy('matches.match_index')->get(['event_days.event_date as date', 'matches.match_index as game', 'matches.result_status as status']);
        $noResult = $scheduled->map(fn ($r): array => ['date' => $r->date, 'game' => $r->game, 'game_status' => $r->status])->all();
        foreach ($noResult as $n) {
            $notes[] = $this->when($n['date'], $n['game']).' is on this squad’s schedule but has no saved result for it.';
        }
        $label = $squad->name.($squad->clan === null ? '' : ' · '.$squad->clan->name);

        return ['data' => ['squad' => ['id' => $squad->id, 'name' => $squad->name, 'clan' => $squad->clan?->name], 'games' => $games, 'scheduled_without_result' => $noResult, 'total_points' => $this->num((string) $results->sum('total_points')), 'total_kills' => (int) $results->sum('team_kills')], 'label' => "Opened {$label}", 'card' => [
            'type' => 'table', 'title' => "{$label} · {$results->count()} games", 'columns' => ['Game', 'Place', 'Kills', 'Pts', 'Players'], 'rows' => $cardRows, 'notes' => array_slice($notes, 0, 8),
        ]];
    }

    /** @return array{data: mixed, card: array<string, mixed>|null, label: string} */
    private function matchReport(string $date, int $game, ?string $eventId): array
    {
        $match = DB::table('matches')->join('event_days', 'event_days.id', '=', 'matches.event_day_id')->whereNull('matches.deleted_at')->whereDate('event_days.event_date', $date)->where('matches.match_index', $game)
            ->when($eventId, fn ($q) => $q->where('event_days.event_id', $eventId))->first(['matches.id', 'matches.current_published_revision_id as rev', 'matches.result_status as status']);
        if ($match === null) {
            return ['data' => ['error' => "No game {$game} on {$date}."], 'card' => null, 'label' => 'Game'];
        }
        if ($match->rev === null) {
            return ['data' => ['match_id' => $match->id, 'saved' => false, 'note' => 'Nothing is saved for this game yet.'], 'card' => null, 'label' => $this->when($date, $game)];
        }
        $teams = DB::table('match_squad_results as sr')->join('squads', 'squads.id', '=', 'sr.squad_id')->join('clans', 'clans.id', '=', 'squads.clan_id')->where('sr.revision_id', $match->rev)->orderBy('sr.placement')
            ->get(['sr.id', 'sr.squad_id', 'squads.name as squad', 'clans.name as clan', 'sr.placement', 'sr.team_kills', 'sr.total_points', 'sr.participation_status as status']);
        $players = DB::table('revision_player_results')->whereIn('match_squad_result_id', $teams->pluck('id'))->get(['match_squad_result_id', 'ign_snapshot', 'kills'])->groupBy('match_squad_result_id');
        $data = $teams->map(fn ($t): array => ['squad_id' => $t->squad_id, 'squad' => $t->squad, 'placement' => $t->placement, 'team_kills' => $t->team_kills, 'points' => $this->num($t->total_points), 'status' => $t->status, 'players' => $players->get($t->id, collect())->map(fn ($p): array => ['ign' => $p->ign_snapshot, 'kills' => $p->kills])->all()])->all();

        return ['data' => ['match_id' => $match->id, 'teams' => $data], 'label' => 'Opened '.$this->when($date, $game), 'card' => [
            'type' => 'table', 'title' => $this->when($date, $game).' · '.$teams->count().' teams', 'columns' => ['Place', 'Team', 'Kills', 'Pts'],
            'rows' => $teams->map(fn ($t): array => [$t->placement ?? '—', $t->squad, $t->team_kills ?? '?', $this->num($t->total_points)])->all(), 'notes' => [],
        ]];
    }

    /** @return array{data: mixed, card: array<string, mixed>|null, label: string} */
    private function standingsFor(?string $eventId, int $limit): array
    {
        $event = $eventId === null ? null : CompetitionEvent::query()->find($eventId);
        if ($event === null) {
            return ['data' => ['error' => 'No competition selected.'], 'card' => null, 'label' => 'Standings'];
        }
        $rows = array_slice($this->standings->handle($event)['standings'], 0, max(3, min(40, $limit)));
        $data = array_map(fn (array $r): array => ['squad_id' => $r['squad']['id'], 'team' => $r['squad']['name'], 'played' => $r['matches_played'], 'kills' => $r['total_kills'], 'wins' => $r['wins'], 'points' => $r['total_points']], $rows);

        return ['data' => ['event' => $event->title, 'standings' => $data], 'label' => 'Opened the standings', 'card' => [
            'type' => 'table', 'title' => "{$event->title} · standings", 'columns' => ['#', 'Team', 'Played', 'Kills', 'Pts'],
            'rows' => array_map(fn (array $r, int $i): array => [$i + 1, $r['team'], $r['played'], $r['kills'], $r['points']], $data, array_keys($data)), 'notes' => [],
        ]];
    }

    /** @return array{data: mixed, card: array<string, mixed>|null, label: string} */
    private function history(string $matchId): array
    {
        $revisions = DB::table('match_result_revisions as r')->leftJoin('users', 'users.id', '=', 'r.authored_by')->where('r.match_id', $matchId)->orderBy('r.revision_number')
            ->get(['r.revision_number as n', 'r.status', 'r.reason', 'r.published_at', 'r.created_at', 'users.name as by']);
        $audit = AuditLog::query()->where('entity_type', 'match')->where('entity_id', $matchId)->orderBy('occurred_at')->limit(30)->with('actor:id,name')->get()
            ->map(fn (AuditLog $a): array => ['when' => $a->occurred_at?->toDateTimeString(), 'action' => $a->action, 'by' => $a->actor?->name, 'reason' => $a->reason])->all();
        $data = ['revisions' => $revisions->map(fn ($r): array => ['n' => $r->n, 'status' => $r->status, 'by' => $r->by, 'when' => $r->published_at ?? $r->created_at, 'reason' => $r->reason])->all(), 'audit' => $audit];

        return ['data' => $data, 'label' => 'Checked who saved this game', 'card' => $revisions->isEmpty() ? null : [
            'type' => 'table', 'title' => 'Save history', 'columns' => ['#', 'By', 'When', 'Status'],
            'rows' => $revisions->map(fn ($r): array => [$r->n, $r->by ?? '—', substr((string) ($r->published_at ?? $r->created_at), 0, 16), $r->status])->all(), 'notes' => [],
        ]];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array{data: mixed, card: array<string, mixed>|null, label: string}
     */
    private function propose(array $args, InvestigatorState $state): array
    {
        $kind = (string) ($args['kind'] ?? '');
        $params = [];
        if ($kind === 'merge_players') {
            $source = Player::query()->find((string) ($args['source_id'] ?? ''));
            $target = Player::query()->find((string) ($args['target_id'] ?? ''));
            if ($source === null || $target === null || $source->id === $target->id) {
                return ['data' => ['error' => 'Both profiles must exist and be different. Use find_players to get their ids.'], 'card' => null, 'label' => 'Proposal'];
            }
            $params = ['source_id' => $source->id, 'target_id' => $target->id, 'source' => $source->current_ign, 'target' => $target->current_ign];
        } elseif ($kind === 'add_alias') {
            $player = Player::query()->find((string) ($args['player_id'] ?? ''));
            $alias = trim((string) ($args['alias'] ?? ''));
            if ($player === null || $alias === '') {
                return ['data' => ['error' => 'Give an existing player id and the printed name.'], 'card' => null, 'label' => 'Proposal'];
            }
            $params = ['player_id' => $player->id, 'player' => $player->current_ign, 'alias' => $alias];
        } else {
            return ['data' => ['error' => 'Unknown action kind.'], 'card' => null, 'label' => 'Proposal'];
        }
        $id = $state->addAction($kind, $params);

        return ['data' => ['proposed' => true, 'note' => 'Shown to the organizer with a Confirm button. Do not say it is done.'], 'label' => 'Prepared a fix to confirm', 'card' => [
            'type' => 'action', 'id' => $id, 'kind' => $kind, 'summary' => mb_substr((string) ($args['summary'] ?? ''), 0, 300), 'params' => $params, 'status' => 'pending',
        ]];
    }

    /** @return array{data: mixed, card: array<string, mixed>|null, label: string} */
    private function registrationReport(string $date, string $squadId): array
    {
        if ($squadId !== '') {
            $squad = Squad::query()->find($squadId);
            if ($squad === null) {
                return ['data' => ['error' => 'No squad with that id. Use find_squads first.'], 'card' => null, 'label' => 'Registration'];
            }
            $regs = DayRegistration::query()->with(['day:id,event_date', 'starters.player:id,current_ign'])->where('squad_id', $squad->id)->get()->sortByDesc(fn ($r) => $r->day->event_date)->take(14);
            $played = DB::table('match_squad_results as sr')->join('match_result_revisions as rv', 'rv.id', '=', 'sr.revision_id')->join('matches', 'matches.id', '=', 'rv.match_id')
                ->whereColumn('matches.current_published_revision_id', 'rv.id')->where('sr.squad_id', $squad->id)->selectRaw('matches.event_day_id as day_id, count(*) as games')->groupBy('matches.event_day_id')->pluck('games', 'day_id');
            $rows = [];
            $data = [];
            foreach ($regs as $r) {
                $games = (int) ($played[$r->event_day_id] ?? 0);
                $names = $r->starters->map(fn ($p): string => (string) $p->player?->current_ign)->all();
                $data[] = ['date' => $r->day->event_date->toDateString(), 'slot' => $r->slot_number, 'starters' => $names, 'games_with_results' => $games, 'no_show' => $games === 0];
                $rows[] = [date('D j M', strtotime($r->day->event_date->toDateString())), $r->slot_number, implode(', ', $names), $games === 0 ? 'no result saved' : "{$games} games"];
            }

            return ['data' => ['squad' => $squad->name, 'registrations' => $data], 'label' => "Opened {$squad->name}'s registrations", 'card' => $rows === [] ? null : [
                'type' => 'table', 'title' => "{$squad->name} · registrations", 'columns' => ['Day', 'Slot', 'Starters', 'Played'], 'rows' => $rows, 'notes' => [],
            ]];
        }
        $days = EventDay::query()->with('event:id,title')->whereDate('event_date', $date)->get();
        if ($date === '' || $days->isEmpty()) {
            return ['data' => ['error' => "No competition day on {$date}."], 'card' => null, 'label' => 'Registration'];
        }
        $rows = [];
        $data = [];
        $registeredIds = [];
        foreach (DayRegistration::query()->with(['squad:id,name', 'starters.player:id,current_ign'])->whereIn('event_day_id', $days->pluck('id'))->orderBy('slot_number')->get() as $r) {
            $names = $r->starters->map(fn ($p): string => (string) $p->player?->current_ign)->all();
            $registeredIds[] = $r->squad_id;
            $data[] = ['slot' => $r->slot_number, 'team' => $r->squad->name, 'squad_id' => $r->squad_id, 'starters' => $names];
            $rows[] = [$r->slot_number, $r->squad->name, implode(', ', $names)];
        }
        $missing = Squad::query()->where('status', 'active')->whereNotIn('id', $registeredIds)->orderBy('name')->pluck('name')->all();

        return ['data' => ['date' => $date, 'registered' => $data, 'not_registered' => $missing], 'label' => 'Opened registrations for '.date('D j M', strtotime($date)), 'card' => $rows === [] ? null : [
            'type' => 'table', 'title' => date('D j M', strtotime($date)).' · '.count($rows).' registered', 'columns' => ['Slot', 'Team', 'Starters'], 'rows' => $rows,
            'notes' => $missing === [] ? [] : [count($missing).' active teams have not registered: '.implode(', ', array_slice($missing, 0, 12)).(count($missing) > 12 ? '…' : '')],
        ]];
    }

    private function published(?string $eventId): Builder
    {
        return $this->publishedSquads($eventId)
            ->join('revision_player_results as player_results', 'player_results.match_squad_result_id', '=', 'squad_results.id')
            ->join('squads', 'squads.id', '=', 'squad_results.squad_id')->join('clans', 'clans.id', '=', 'squads.clan_id');
    }

    private function publishedSquads(?string $eventId): Builder
    {
        return DB::table('match_squad_results as squad_results')
            ->join('match_result_revisions as revisions', 'revisions.id', '=', 'squad_results.revision_id')
            ->join('matches', 'matches.id', '=', 'revisions.match_id')->join('event_days', 'event_days.id', '=', 'matches.event_day_id')->join('events', 'events.id', '=', 'event_days.event_id')
            ->whereColumn('matches.current_published_revision_id', 'revisions.id')->where('revisions.status', 'published')
            ->whereNull('matches.deleted_at')->whereNull('event_days.deleted_at')->whereNull('events.deleted_at')
            ->when($eventId, fn ($q) => $q->where('events.id', $eventId));
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, array{games: int, kills: int}>
     */
    private function playerTotals(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $out = [];
        $rows = $this->publishedSquads(null)->join('revision_player_results as pr', 'pr.match_squad_result_id', '=', 'squad_results.id')->whereIn('pr.player_id', $ids)
            ->groupBy('pr.player_id')->selectRaw('pr.player_id, count(*) as games, coalesce(sum(pr.kills), 0) as kills')->get();
        foreach ($rows as $row) {
            $out[$row->player_id] = ['games' => (int) $row->games, 'kills' => (int) $row->kills];
        }

        return $out;
    }

    private function when(mixed $date, mixed $game): string
    {
        return date('D j M', strtotime((string) $date)).' · G'.$game;
    }

    private function num(mixed $value): string
    {
        $text = rtrim(rtrim(number_format((float) $value, 4, '.', ''), '0'), '.');

        return $text === '' ? '0' : $text;
    }
}
