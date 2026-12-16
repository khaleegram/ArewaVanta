<?php

namespace App\Domain\Competition\Intake;

use App\Models\CompetitionMatch;
use App\Models\DayRegistration;
use App\Models\Player;
use App\Models\Squad;
use Carbon\CarbonInterface;

/**
 * Loads one saved game into the plain shape the intake engine works on: which squad owns each
 * slot, who is known on that squad, and what is already saved. Needs no logged-in user.
 */
final class IntakeSheet
{
    /**
     * @return array{match_id: string, date: string, game: int, squad_size: int, slots: array<int, array{squad_id: string, name: string, clan_id: ?string, clan: ?string, expected: bool, context: list<string>, starters: list<string>}>, saved: array<int, int>}
     */
    public function forMatch(CompetitionMatch $match, bool $withOwnResults = true): array
    {
        $match->loadMissing('day.event');
        $event = $match->day->event;
        $slotOf = $this->slotOwners($match);
        $squads = Squad::query()->with('clan:id,name')->whereIn('id', array_keys($slotOf))->get()->keyBy('id');

        $history = [];
        $matches = CompetitionMatch::query()->whereHas('day', fn ($query) => $query->where('event_id', $event->id))
            ->with('currentResult.squadResults.playerResults')->get();
        $saved = [];
        foreach ($matches as $other) {
            foreach ($other->currentResult?->squadResults ?? [] as $squadResult) {
                if ($other->id === $match->id) {
                    if (isset($slotOf[$squadResult->squad_id]) && $squadResult->placement !== null) {
                        $saved[$slotOf[$squadResult->squad_id]['slot']] = (int) $squadResult->placement;
                    }
                    if (! $withOwnResults) {
                        continue;
                    }
                }
                foreach ($squadResult->playerResults as $playerResult) {
                    $history[$squadResult->squad_id][] = (string) $playerResult->player_id;
                }
            }
        }
        $clanIds = $squads->pluck('clan_id')->unique()->all();
        $clanPlayers = Player::query()->where('status', 'active')->whereIn('clan_id', $clanIds)->get(['id', 'clan_id'])->groupBy('clan_id');

        $starters = DayRegistration::query()->with('starters')->where('event_day_id', $match->event_day_id)->get()
            ->mapWithKeys(fn (DayRegistration $r): array => [$r->squad_id => $r->starters->pluck('player_id')->map(fn ($id): string => (string) $id)->all()]);

        $slots = [];
        foreach ($slotOf as $squadId => $info) {
            $squad = $squads->get($squadId);
            if ($squad === null) {
                continue;
            }
            $slots[$info['slot']] = [
                'squad_id' => $squadId, 'name' => $squad->name, 'clan_id' => $squad->clan_id, 'clan' => $squad->clan?->name,
                'expected' => $info['expected'], 'starters' => $starters->get($squadId, []),
                'context' => array_values(array_unique([...$starters->get($squadId, []), ...($clanPlayers->get($squad->clan_id, collect())->pluck('id')->all()), ...($history[$squadId] ?? [])])),
            ];
        }
        ksort($slots);

        return ['match_id' => $match->id, 'date' => $match->day->event_date->toDateString(), 'game' => (int) $match->match_index, 'squad_size' => (int) $event->squad_size, 'slots' => $slots, 'saved' => $saved];
    }

    /**
     * Every game played in the last days, in the shape GameInference ranks.
     *
     * @return list<array{match_id: string, event_id: string, date: string, game: int, slots: list<int>, saved: array<int, int>}>
     */
    public function recentGames(CarbonInterface $today, int $days = 21): array
    {
        $games = [];
        $matches = CompetitionMatch::query()->whereHas('day', fn ($query) => $query->whereDate('event_date', '>=', $today->copy()->subDays($days)->toDateString())->whereDate('event_date', '<=', $today->toDateString()))
            ->with(['day.event', 'currentResult.squadResults'])->get();
        foreach ($matches as $match) {
            $owners = $this->slotOwners($match);
            $saved = [];
            foreach ($match->currentResult?->squadResults ?? [] as $squadResult) {
                if (isset($owners[$squadResult->squad_id]) && $squadResult->placement !== null) {
                    $saved[$owners[$squadResult->squad_id]['slot']] = (int) $squadResult->placement;
                }
            }
            $games[] = ['match_id' => $match->id, 'event_id' => $match->day->event_id, 'date' => $match->day->event_date->toDateString(), 'game' => (int) $match->match_index,
                'slots' => array_values(array_map(fn (array $o): int => $o['slot'], $owners)), 'saved' => $saved];
        }

        return $games;
    }

    /** @return array<string, array{slot: int, expected: bool}> squad id => slot */
    private function slotOwners(CompetitionMatch $match): array
    {
        $match->loadMissing('day.event');
        $eventSlots = $match->day->event->squadEntries()->where('status', 'active')->whereNotNull('slot_number')->pluck('slot_number', 'squad_id');
        $owners = [];
        foreach ($match->squadEntries()->where('entry_status', 'expected')->get() as $entry) {
            $slot = $entry->source_team_number ?? $eventSlots->get($entry->squad_id);
            if ($slot !== null) {
                $owners[$entry->squad_id] = ['slot' => (int) $slot, 'expected' => true];
            }
        }
        foreach ($eventSlots as $squadId => $slot) {
            $owners[$squadId] ??= ['slot' => (int) $slot, 'expected' => false];
        }

        return $owners;
    }
}
