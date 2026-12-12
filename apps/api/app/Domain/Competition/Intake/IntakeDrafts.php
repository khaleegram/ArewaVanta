<?php

namespace App\Domain\Competition\Intake;

use App\Domain\Competition\ClanTag;
use App\Domain\Competition\PlayerNameSearch;
use App\Domain\Competition\ResultPermissions;
use App\Domain\Competition\ScreenshotImport\DeepSeekScreenshotReader;
use App\Domain\Competition\ScreenshotImport\ScreenshotImportFailed;
use App\Domain\Competition\ScreenshotImport\ScreenshotImportUnavailable;
use App\Models\Clan;
use App\Models\CompetitionEvent;
use App\Models\CompetitionMatch;
use App\Models\IntakeDraft;
use App\Models\IntakeFile;
use App\Models\IntakeRuling;
use App\Models\Player;
use App\Models\PlayerAlias;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * The life of one draft: files in, a reading, a game, a draft the organizer edits, and the
 * decisions they make. Every rebuild is deterministic and never calls the language model again.
 */
final class IntakeDrafts
{
    public function __construct(
        private readonly DeepSeekScreenshotReader $reader,
        private readonly BuildIntakeDraft $builder,
        private readonly IntakeSheet $sheets,
        private readonly GameInference $inference,
        private readonly ResultPermissions $permissions,
        private readonly PublishIntakeDraft $publisher,
    ) {}

    /** @param  list<UploadedFile>  $files */
    public function start(User $actor, CompetitionEvent $event, array $files, ?string $matchId): IntakeDraft
    {
        abort_unless($this->permissions->canManage($actor, $event), 403);
        if ($matchId !== null) {
            abort_unless(CompetitionMatch::query()->whereKey($matchId)->whereHas('day', fn ($q) => $q->where('event_id', $event->id))->exists(), 422, 'That game is not part of this competition.');
        }
        $draft = IntakeDraft::query()->create([
            'event_id' => $event->id, 'match_id' => $matchId, 'user_id' => $actor->id, 'status' => 'reading',
            'game' => $matchId !== null ? ['source' => 'selected', 'certain' => true, 'ranked' => []] : null,
            'decisions' => $this->emptyDecisions(),
        ]);
        $seen = [];
        foreach ($files as $file) {
            $hash = hash_file('sha256', $file->getRealPath());
            if (isset($seen[$hash])) {
                continue;
            }
            $seen[$hash] = true;
            $stored = $file->store('intake/'.$draft->id, 'local');
            IntakeFile::query()->create(['draft_id' => $draft->id, 'disk' => 'local', 'path' => $stored, 'name' => mb_substr($file->getClientOriginalName(), 0, 200), 'mime' => (string) $file->getMimeType(), 'sha256' => $hash]);
        }

        return $draft;
    }

    /** Reads the files and builds the first draft. Safe to run after the response was sent. */
    public function process(IntakeDraft $draft): void
    {
        if ($draft->refresh()->status !== 'reading') {
            return;
        }
        try {
            $files = [];
            foreach ($draft->files()->orderBy('id')->get() as $file) {
                $bytes = Storage::disk($file->disk)->get($file->path);
                if (is_string($bytes)) {
                    $files[] = ['bytes' => $bytes, 'mime' => $file->mime];
                }
            }
            $extraction = $this->reader->extractBytes($files);
            $draft->forceFill(['reading' => ['teams' => $extraction['teams'], 'warnings' => $extraction['warnings'] ?? [], 'model' => $extraction['model'] ?? null]])->save();
            if ($draft->match_id === null) {
                $this->inferGame($draft);
            }
            $draft->forceFill(['status' => 'ready', 'error' => null])->save();
            $this->rebuild($draft);
        } catch (ScreenshotImportFailed|ScreenshotImportUnavailable $exception) {
            $draft->forceFill(['status' => 'failed', 'error' => $exception->getMessage()])->save();
        } catch (\Throwable $exception) {
            report($exception);
            $draft->forceFill(['status' => 'failed', 'error' => 'The screenshots could not be read this time. Try again, or enter the results by hand.'])->save();
        }
    }

    public function rebuild(IntakeDraft $draft): void
    {
        $draft->refresh();
        if ($draft->reading === null) {
            return;
        }
        $teams = IntakeReading::teams($draft->reading['teams'] ?? []);
        if ($draft->match_id === null) {
            $draft->forceFill(['draft' => ['rows' => [], 'issues' => [], 'questions' => [], 'stats' => ['teams' => count($teams), 'players' => 0, 'matched' => 0, 'probable' => 0, 'new' => 0, 'unattributed' => 0, 'questions' => 0], 'squads' => []]])->save();

            return;
        }
        $match = CompetitionMatch::query()->with('day')->findOrFail($draft->match_id);
        $sheet = $this->sheets->forMatch($match);
        $decisions = [...$this->emptyDecisions(), ...($draft->decisions ?? [])];
        $teams = $this->withOverrides($teams, $decisions);
        foreach ($decisions['squads'] as $key => $squadId) {
            foreach ($sheet['slots'] as $entry) {
                if ($entry['squad_id'] === $squadId && ctype_digit((string) $key)) {
                    $sheet['slots'][(int) $key] = $entry;
                }
            }
        }
        $built = $this->builder->build($teams, $sheet, ['links' => $decisions['links'], 'skips' => $decisions['skips'], 'creates' => $decisions['creates'], 'penalties' => $decisions['penalties'],
            'wrong_slot_scores_zero' => IntakeRuling::query()->where('event_id', $draft->event_id)->where('kind', IntakeRuling::WRONG_SLOT_ZERO)->where('active', true)->exists()]);
        $built['rows'] = array_values(array_filter($built['rows'], fn (array $row): bool => ! in_array($row['key'], $decisions['drops'], true)));
        $built['match'] = ['id' => $match->id, 'date' => $sheet['date'], 'game' => $sheet['game']];
        $built['squads'] = array_values(array_map(fn (int $slot, array $entry): array => ['slot' => $slot, 'squad_id' => $entry['squad_id'], 'name' => $entry['name'], 'clan' => $entry['clan']], array_keys($sheet['slots']), $sheet['slots']));
        $built['squad_size'] = $sheet['squad_size'];
        $draft->forceFill(['draft' => $built, 'base_lock_version' => $draft->base_lock_version ?? (PublishIntakeDraft::lockVersion($match) ?? 0)])->save();
    }

    /**
     * @param  list<array<string, mixed>>  $ops
     */
    public function edit(User $actor, IntakeDraft $draft, int $version, array $ops): IntakeDraft
    {
        abort_unless($this->permissions->canManage($actor, CompetitionEvent::query()->findOrFail($draft->event_id)), 403);

        return DB::transaction(function () use ($actor, $draft, $version, $ops): IntakeDraft {
            $draft = IntakeDraft::query()->lockForUpdate()->findOrFail($draft->id);
            abort_unless(in_array($draft->status, ['ready', 'failed'], true), 409, 'This review is already finished.');
            abort_unless($draft->version === $version, 409, 'This review changed in another window. Reload it to see the latest.');
            $decisions = [...$this->emptyDecisions(), ...($draft->decisions ?? [])];
            foreach ($ops as $op) {
                $this->apply($actor, $draft, $decisions, (array) $op);
            }
            $draft->forceFill(['decisions' => $decisions, 'version' => $draft->version + 1])->save();
            $this->rebuild($draft);

            return $draft->refresh();
        });
    }

    public function discard(User $actor, IntakeDraft $draft): void
    {
        abort_unless($this->permissions->canManage($actor, CompetitionEvent::query()->findOrFail($draft->event_id)), 403);
        abort_unless(in_array($draft->status, ['reading', 'ready', 'failed'], true), 409, 'This review is already finished.');
        $draft->forceFill(['status' => 'discarded'])->save();
    }

    /** @return array<string, mixed> */
    public function resource(IntakeDraft $draft): array
    {
        $match = $draft->match_id !== null ? CompetitionMatch::query()->with('day')->find($draft->match_id) : null;

        return [
            'id' => $draft->id, 'event_id' => $draft->event_id, 'status' => $draft->status, 'version' => $draft->version, 'error' => $draft->error,
            'match' => $match === null ? null : ['id' => $match->id, 'date' => $match->day->event_date->toDateString(), 'game' => (int) $match->match_index, 'map' => $match->map_label],
            'game' => $draft->game, 'draft' => $draft->draft, 'warnings' => $draft->reading['warnings'] ?? [], 'drops' => $draft->decisions['drops'] ?? [],
            'files' => $draft->files()->orderBy('id')->get(['id', 'name'])->map(fn (IntakeFile $f): array => ['id' => $f->id, 'name' => $f->name])->all(),
            'can_undo' => $this->publisher->canUndo($draft), 'rule_wrong_slot_zero' => IntakeRuling::query()->where('event_id', $draft->event_id)->where('kind', IntakeRuling::WRONG_SLOT_ZERO)->where('active', true)->exists(),
            'published_at' => $draft->published_at?->toIso8601String(), 'updated_at' => $draft->updated_at?->toIso8601String(),
        ];
    }

    private function inferGame(IntakeDraft $draft): void
    {
        $event = CompetitionEvent::query()->findOrFail($draft->event_id);
        $today = now($event->timezone ?: config('app.timezone'));
        $teams = IntakeReading::teams($draft->reading['teams'] ?? []);
        $games = array_values(array_filter($this->sheets->recentGames($today), fn (array $g): bool => $g['event_id'] === $draft->event_id));
        $found = $this->inference->rank(array_map(fn (array $t): array => ['slot' => $t['slot'], 'placement' => $t['placement']], $teams), $games, $today->toDateString());
        $draft->forceFill(['match_id' => $found['chosen'], 'game' => ['source' => 'inferred', 'certain' => $found['certain'], 'ranked' => $found['ranked']]])->save();
    }

    /**
     * @param  list<array{slot: ?int, placement: ?int, team_kills: ?int, players: list<array{name: string, kills: ?int}>}>  $teams
     * @param  array<string, mixed>  $decisions
     * @return list<array<string, mixed>>
     */
    private function withOverrides(array $teams, array $decisions): array
    {
        $out = [];
        foreach ($teams as $team) {
            $key = $team['slot'] !== null ? (string) $team['slot'] : 'p'.($team['placement'] ?? 0);
            $row = $decisions['rows'][$key] ?? [];
            if (array_key_exists('placement', $row)) {
                $team['placement'] = $row['placement'];
            }
            if (array_key_exists('team_kills', $row)) {
                $team['team_kills'] = $row['team_kills'];
            }
            foreach ($team['players'] as $i => $player) {
                $override = $decisions['kills'][$key.'|'.PlayerNameSearch::key($player['name'])] ?? null;
                if ($override !== null) {
                    $team['players'][$i]['kills'] = $override;
                }
            }
            $out[] = $team;
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $decisions
     * @param  array<string, mixed>  $op
     */
    private function apply(User $actor, IntakeDraft $draft, array &$decisions, array $op): void
    {
        $type = (string) ($op['op'] ?? '');
        $name = isset($op['name']) ? PlayerNameSearch::key((string) $op['name']) : '';
        switch ($type) {
            case 'set_game':
                abort_unless(CompetitionMatch::query()->whereKey((string) ($op['match_id'] ?? ''))->whereHas('day', fn ($q) => $q->where('event_id', $draft->event_id))->exists(), 422, 'That game is not part of this competition.');
                $draft->forceFill(['match_id' => $op['match_id'], 'base_lock_version' => null, 'game' => [...($draft->game ?? []), 'source' => 'organizer', 'certain' => true]])->save();
                break;
            case 'link':
                $player = Player::query()->find((string) ($op['player_id'] ?? ''));
                abort_if($player === null || $name === '', 422, 'Choose an existing player.');
                $decisions['links'][$name] = $player->id;
                $decisions['skips'] = array_values(array_diff($decisions['skips'], [$name]));
                $decisions['creates'] = array_values(array_diff($decisions['creates'], [$name]));
                $this->remember((string) $op['name'], $player);
                break;
            case 'skip':
                abort_if($name === '', 422, 'Name the player.');
                $decisions['skips'] = array_values(array_unique([...$decisions['skips'], $name]));
                unset($decisions['links'][$name]);
                break;
            case 'create':
                abort_if($name === '', 422, 'Name the player.');
                $decisions['creates'] = array_values(array_unique([...$decisions['creates'], $name]));
                $decisions['skips'] = array_values(array_diff($decisions['skips'], [$name]));
                unset($decisions['links'][$name]);
                break;
            case 'row':
                $key = (string) ($op['key'] ?? '');
                abort_if($key === '', 422, 'Choose a team.');
                foreach (['placement', 'team_kills'] as $field) {
                    if (array_key_exists($field, $op)) {
                        $value = $op[$field];
                        abort_unless($value === null || (is_int($value) && $value >= 0 && $value <= 999), 422, 'Numbers must be whole and between 0 and 999.');
                        $decisions['rows'][$key][$field] = $value;
                    }
                }
                break;
            case 'kills':
                $value = $op['kills'] ?? null;
                abort_unless($name !== '' && ($value === null || (is_int($value) && $value >= 0 && $value <= 999)), 422, 'Kills must be a whole number from 0 to 999.');
                $decisions['kills'][(string) ($op['key'] ?? '').'|'.$name] = $value;
                break;
            case 'penalty':
                abort_if(($op['key'] ?? '') === '' || ! is_bool($op['on'] ?? null), 422, 'Choose a team.');
                $decisions['penalties'][(string) $op['key']] = $op['on'];
                break;
            case 'ruling':
                abort_unless(($op['kind'] ?? '') === IntakeRuling::WRONG_SLOT_ZERO && is_bool($op['active'] ?? null), 422, 'Unknown rule.');
                IntakeRuling::query()->updateOrCreate(['event_id' => $draft->event_id, 'kind' => $op['kind']], ['active' => $op['active'], 'user_id' => $actor->id]);
                $decisions['penalties'] = [];
                break;
            case 'rebase':
                $draft->forceFill(['base_lock_version' => null])->save();
                break;
            case 'drop':
                $decisions['drops'] = array_values(array_unique([...$decisions['drops'], (string) ($op['key'] ?? '')]));
                break;
            case 'restore':
                $decisions['drops'] = array_values(array_diff($decisions['drops'], [(string) ($op['key'] ?? '')]));
                break;
            case 'squad':
                abort_unless(ctype_digit((string) ($op['key'] ?? '')) && is_string($op['squad_id'] ?? null), 422, 'Choose a slot and a squad.');
                $decisions['squads'][(string) $op['key']] = $op['squad_id'];
                break;
            default:
                abort(422, 'Unknown change.');
        }
    }

    /** What the organizer says a printed name is becomes a permanent alias. */
    private function remember(string $printed, Player $player): void
    {
        $tags = Clan::query()->get(['id', 'tag', 'tags'])->flatMap(fn ($clan): array => $clan->tagList())->all();
        $key = PlayerNameSearch::key(ClanTag::strip($printed, $tags));
        if ($key !== '' && $key !== PlayerNameSearch::key($player->current_ign) && mb_strlen($printed) <= 100) {
            PlayerAlias::query()->firstOrCreate(['player_id' => $player->id, 'alias_key' => $key], ['alias' => $printed, 'source' => 'organizer']);
        }
    }

    /** @return array<string, mixed> */
    private function emptyDecisions(): array
    {
        return ['links' => [], 'skips' => [], 'creates' => [], 'rows' => [], 'kills' => [], 'drops' => [], 'squads' => [], 'penalties' => []];
    }
}
