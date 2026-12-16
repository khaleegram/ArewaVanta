<?php

namespace Tests\Feature;

use App\Domain\Competition\Intake\BuildIntakeDraft;
use App\Models\Player;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class RegistrationHooksTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_player_outside_the_registered_starters_gets_an_info_note(): void
    {
        $a = Player::factory()->create(['current_ign' => 'KANO']);
        $b = Player::factory()->create(['current_ign' => 'SANI']);
        $sheet = ['squad_size' => 4, 'slots' => [7 => ['squad_id' => 's1', 'name' => 'Lions', 'clan_id' => null, 'clan' => null, 'expected' => true, 'context' => [$a->id, $b->id], 'starters' => [$a->id]]]];
        $draft = app(BuildIntakeDraft::class)->build([['slot' => 7, 'placement' => 1, 'team_kills' => 5, 'players' => [['name' => 'KANO', 'kills' => 3], ['name' => 'SANI', 'kills' => 2]]]], $sheet);

        $codes = array_column($draft['issues'], 'code');
        $this->assertContains('not_registered', $codes);
        $this->assertSame(1, $draft['rows'][0]['placement']);
    }
}
