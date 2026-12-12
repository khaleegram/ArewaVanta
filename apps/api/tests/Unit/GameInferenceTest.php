<?php

namespace Tests\Unit;

use App\Domain\Competition\Intake\GameInference;
use PHPUnit\Framework\TestCase;

final class GameInferenceTest extends TestCase
{
    private const SLOTS = [1, 5, 9, 12, 14];

    public function test_the_next_empty_game_is_chosen_without_being_named(): void
    {
        $result = (new GameInference)->rank($this->reading(), [
            $this->game('a', '2026-12-05', 1, [1 => 5, 5 => 4, 9 => 3]),
            $this->game('b', '2026-12-05', 2, []),
            $this->game('c', '2026-12-05', 3, []),
        ], '2026-12-05');

        $this->assertSame('b', $result['chosen']);
        $this->assertFalse($result['certain'], 'Order of play alone is an assumption the organizer can change.');
    }

    public function test_a_reading_equal_to_a_saved_game_is_recognised_as_a_resend(): void
    {
        $result = (new GameInference)->rank($this->reading(), [
            $this->game('a', '2026-12-05', 1, [1 => 1, 5 => 2, 9 => 3, 12 => 4, 14 => 5]),
            $this->game('b', '2026-12-05', 2, []),
        ], '2026-12-05');

        $this->assertContains('placements equal the saved results (a re-send)', $result['ranked'][array_search('a', array_column($result['ranked'], 'match_id'), true)]['reasons']);
    }

    public function test_future_games_are_never_chosen_unless_the_organizer_names_them(): void
    {
        $games = [$this->game('now', '2026-12-09', 1, [1 => 5, 5 => 4, 9 => 3, 12 => 2, 14 => 1]), $this->game('later', '2026-12-12', 1, [])];
        $result = (new GameInference)->rank($this->reading(), $games, '2026-12-09');

        $this->assertNotContains('later', array_column($result['ranked'], 'match_id'));
        $named = (new GameInference)->rank($this->reading(), $games, '2026-12-09', '2026-12-12', 1);
        $this->assertSame('later', $named['chosen']);
    }

    public function test_a_single_empty_game_is_certain_and_a_close_call_offers_alternatives(): void
    {
        $only = (new GameInference)->rank($this->reading(), [$this->game('a', '2026-12-05', 1, [1 => 5, 5 => 4]), $this->game('b', '2026-12-05', 2, [])], '2026-12-05');
        $this->assertTrue($only['certain']);

        $close = (new GameInference)->rank($this->reading(), [$this->game('a', '2026-12-05', 1, []), $this->game('b', '2026-12-05', 2, [])], '2026-12-05');
        $this->assertFalse($close['certain']);
        $this->assertCount(2, $close['ranked']);
    }

    /** @return list<array{slot: int, placement: int}> */
    private function reading(): array
    {
        return array_map(fn (int $slot, int $place): array => ['slot' => $slot, 'placement' => $place], self::SLOTS, [1, 2, 3, 4, 5]);
    }

    /**
     * @param  array<int, int>  $saved
     * @return array{match_id: string, date: string, game: int, slots: list<int>, saved: array<int, int>}
     */
    private function game(string $id, string $date, int $game, array $saved): array
    {
        return ['match_id' => $id, 'date' => $date, 'game' => $game, 'slots' => self::SLOTS, 'saved' => $saved];
    }
}
