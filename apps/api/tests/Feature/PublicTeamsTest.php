<?php

namespace Tests\Feature;

use App\Models\Squad;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class PublicTeamsTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_lists_active_teams_publicly_by_their_own_names(): void
    {
        Squad::factory()->create(['name' => 'Lions Alpha', 'status' => 'active']);
        Squad::factory()->create(['name' => 'Hidden Pending', 'status' => 'pending']);

        $this->getJson('/api/v1/teams?search=lions')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Lions Alpha');
    }
}
