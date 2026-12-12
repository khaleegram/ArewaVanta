<?php

namespace Tests\Feature;

use App\Domain\Competition\Intake\BuildIntakeDraft;
use App\Domain\Competition\Intake\IntakeIssue;
use App\Domain\Competition\Intake\IntakeReading;
use App\Domain\Competition\Intake\ReadingChecks;
use App\Domain\Competition\PlayerIdentity;
use App\Domain\Competition\PlayerNameSearch;
use App\Models\Clan;
use App\Models\Player;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

final class IntakeEngineTest extends TestCase
{
    use LazilyRefreshDatabase;

    private Clan $bagatatas;

    private Clan $northern;

    /** @var array<string, Player> */
    private array $people = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bagatatas = Clan::factory()->create(['name' => 'BAGATATAS', 'tag' => 'BG']);
        $this->northern = Clan::factory()->create(['name' => 'Northern Elites', 'tag' => 'NE']);
        foreach ([['MHD.rnx', $this->bagatatas], ['Malleri', $this->bagatatas], ['BOTPLAYS?', $this->northern], ['Hitman', $this->northern], ['SAYYID', $this->northern]] as [$ign, $clan]) {
            $this->people[$ign] = Player::factory()->create(['clan_id' => $clan->id, 'current_ign' => $ign]);
        }
    }

    public function test_one_player_on_two_lines_of_a_team_is_merged_and_never_blocks(): void
    {
        $draft = $this->build([['slot' => 13, 'placement' => 3, 'team_kills' => null, 'players' => [['name' => 'NE·FAREEDA', 'kills' => 8], ['name' => 'BOTPLAYS?', 'kills' => 5]]]], [13 => $this->slot($this->northern, 'NE One', [$this->people['BOTPLAYS?']->id])]);

        $this->assertCount(1, $draft['rows']);
        $players = $draft['rows'][0]['players'];
        $this->assertSame(13, $players[0]['kills'] + ($players[1]['kills'] ?? 0));
        $this->assertSame(13, $draft['rows'][0]['team_kills']);
    }

    public function test_unknown_names_are_created_and_labelled_but_unreadable_ones_are_not(): void
    {
        $draft = $this->build([['slot' => 9, 'placement' => 1, 'team_kills' => null, 'players' => [['name' => 'MHD.rnx', 'kills' => 4], ['name' => 'Zelkova99', 'kills' => 3], ['name' => '\\Q\\', 'kills' => 2]]]], [9 => $this->slot($this->bagatatas, 'BAGATATAS', [$this->people['MHD.rnx']->id])]);

        $byName = collect($draft['rows'][0]['players'])->keyBy('printed');
        $this->assertSame($this->people['MHD.rnx']->id, $byName['MHD.rnx']['player_id']);
        $this->assertTrue($byName['Zelkova99']['create']);
        $this->assertSame('new', $byName['Zelkova99']['status']);
        $this->assertFalse($byName['\\Q\\']['create']);
        $this->assertSame('unreadable', $byName['\\Q\\']['status']);
        $this->assertSame(9, $draft['rows'][0]['team_kills']);
        $this->assertSame(2, $draft['rows'][0]['unattributed_kills']);
        $this->assertSame([], $draft['questions'], 'New and unreadable names are labelled, not questions.');
    }

    public function test_a_slot_with_no_squad_is_kept_as_unassigned_with_a_suggestion(): void
    {
        $draft = $this->build(
            [['slot' => 21, 'placement' => 8, 'team_kills' => 3, 'players' => [['name' => 'MHD.rnx', 'kills' => 2], ['name' => 'Malleri', 'kills' => 1]]]],
            [5 => $this->slot($this->bagatatas, 'BAGATATAS', [$this->people['MHD.rnx']->id, $this->people['Malleri']->id])],
        );

        $row = $draft['rows'][0];
        $this->assertSame('unassigned', $row['status']);
        $this->assertNull($row['squad_id']);
        $this->assertSame(8, $row['placement']);
        $this->assertSame(3, $row['team_kills']);
        $this->assertSame(5, $row['suggested_squad']['slot']);
        $this->assertContains('unassigned_slot', array_column($draft['issues'], 'code'));
    }

    public function test_a_player_seen_on_two_teams_stays_with_the_team_that_knows_him(): void
    {
        $sayyid = $this->people['SAYYID'];
        $draft = $this->build([
            ['slot' => 1, 'placement' => 3, 'team_kills' => null, 'players' => [['name' => 'SAYYID', 'kills' => 18]]],
            ['slot' => 12, 'placement' => 5, 'team_kills' => null, 'players' => [['name' => 'SAYYID', 'kills' => 4], ['name' => 'Hitman', 'kills' => 2]]],
        ], [1 => $this->slot($this->bagatatas, 'BAGATATAS', []), 12 => $this->slot($this->northern, 'NE One', [$sayyid->id, $this->people['Hitman']->id])]);

        $slot12 = collect($draft['rows'])->firstWhere('slot', 12);
        $slot1 = collect($draft['rows'])->firstWhere('slot', 1);
        $this->assertSame($sayyid->id, $slot12['players'][0]['player_id']);
        $this->assertNull($slot1['players'][0]['player_id']);
        $this->assertSame(18, $slot1['team_kills'], 'Kills stay in the team total even when the line is unattributed.');
        $this->assertContains('player_in_two_slots', array_column($draft['issues'], 'code'));
    }

    public function test_the_printed_clan_tag_never_outweighs_the_name(): void
    {
        $draft = $this->build([['slot' => 1, 'placement' => 1, 'team_kills' => null, 'players' => [['name' => 'BG・Hitman', 'kills' => 5]]]], [1 => $this->slot($this->bagatatas, 'BAGATATAS', [$this->people['MHD.rnx']->id])]);

        $player = $draft['rows'][0]['players'][0];
        $this->assertSame($this->people['Hitman']->id, $player['player_id']);
        $this->assertTrue($player['guest']);
    }

    public function test_players_of_another_clan_in_a_slot_are_flagged_and_can_score_zero_when_the_rule_is_on(): void
    {
        $teams = [['slot' => 1, 'placement' => 3, 'team_kills' => null, 'players' => [['name' => 'SAYYID', 'kills' => 18], ['name' => 'Hitman', 'kills' => 6]]]];
        $slots = [1 => $this->slot($this->bagatatas, 'BAGATATAS', [$this->people['MHD.rnx']->id]), 12 => $this->slot($this->northern, 'NE One', [$this->people['SAYYID']->id, $this->people['Hitman']->id])];

        $plain = $this->build($teams, $slots);
        $this->assertSame('out_of_slot', $plain['rows'][0]['status']);
        $this->assertNull($plain['rows'][0]['penalty']);
        $this->assertSame(24, $plain['rows'][0]['team_kills'], 'The team total is always kept.');

        $strict = $this->build($teams, $slots, ['wrong_slot_scores_zero' => true]);
        $this->assertSame(0, $strict['rows'][0]['penalty']['points']);
    }

    public function test_the_organizers_stated_identity_wins_and_is_not_asked_again(): void
    {
        $key = PlayerNameSearch::key('NE · RELOADING?');
        $draft = $this->build([['slot' => 13, 'placement' => 2, 'team_kills' => null, 'players' => [['name' => 'NE · RELOADING?', 'kills' => 4]]]], [13 => $this->slot($this->northern, 'NE One', [])], ['links' => [$key => $this->people['BOTPLAYS?']->id]]);

        $this->assertSame('linked', $draft['rows'][0]['players'][0]['status']);
        $this->assertSame($this->people['BOTPLAYS?']->id, $draft['rows'][0]['players'][0]['player_id']);
        $this->assertSame([], $draft['questions']);
    }

    public function test_reading_checks_warn_but_never_reject(): void
    {
        $teams = IntakeReading::teams([
            ['team_number' => 1, 'placement' => 1, 'team_kills' => 5, 'players' => [['name' => 'A', 'kills' => 9]]],
            ['team_number' => 2, 'placement' => 1, 'team_kills' => 2, 'players' => []],
            ['team_number' => 3, 'placement' => 4, 'team_kills' => 2, 'players' => []],
        ]);
        $codes = array_column((new ReadingChecks)->check($teams), 'code');

        $this->assertContains('kills_exceed_total', $codes);
        $this->assertContains('placement_repeated', $codes);
        $this->assertContains('placement_gaps', $codes);
        $this->assertNotContains(IntakeIssue::NEEDS_YOU, array_column((new ReadingChecks)->check($teams), 'level'));
    }

    /**
     * @param  list<array<string, mixed>>  $teams
     * @param  array<int, array<string, mixed>>  $slots
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    private function build(array $teams, array $slots, array $options = []): array
    {
        return (new BuildIntakeDraft(new PlayerIdentity, new ReadingChecks))->build($teams, ['slots' => $slots, 'squad_size' => 4], $options);
    }

    /**
     * @param  list<string>  $context
     * @return array<string, mixed>
     */
    private function slot(Clan $clan, string $name, array $context): array
    {
        return ['squad_id' => 'squad-'.$name, 'name' => $name, 'clan_id' => $clan->id, 'clan' => $clan->name, 'expected' => true, 'context' => $context];
    }
}
