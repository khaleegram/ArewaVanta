<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Enums\RoleScope;
use App\Models\RoleAssignment;
use App\Models\SiteView;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

final class AnalyticsTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function browser(string $userAgent): static
    {
        return $this->withHeader('User-Agent', $userAgent);
    }

    public function test_public_page_views_are_recorded_with_traffic_details_and_private_paths_are_ignored(): void
    {
        $this->browser('Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/125.0.0.0 Mobile Safari/537.36')
            ->postJson('/api/v1/analytics/view', [
                'path' => '/competitions/weekend?ref=share',
                'referrer' => 'https://facebook.com/groups/arewavanta',
                'visitor_id' => 'visitor-abc-123',
            ])->assertNoContent();

        $view = SiteView::query()->firstOrFail();
        $this->assertSame('/competitions/weekend', $view->path);
        $this->assertSame('mobile', $view->device);
        $this->assertSame('Chrome', $view->browser);
        $this->assertSame('Android', $view->os);
        $this->assertSame('facebook.com', $view->referrer_host);
        $this->assertSame('visitor-abc-123', $view->visitor_id);
        $this->assertNull($view->user_id);
        $this->assertNotNull($view->viewed_at);

        $this->browser('Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 Chrome/125.0.0.0 Safari/537.36')
            ->postJson('/api/v1/analytics/view', ['path' => '/manage/analytics', 'visitor_id' => 'visitor-abc-123'])
            ->assertNoContent();
        $this->browser('Googlebot/2.1 (+http://www.google.com/bot.html)')
            ->postJson('/api/v1/analytics/view', ['path' => '/', 'visitor_id' => 'bot-visitor-123'])
            ->assertNoContent();
        $this->assertSame(1, SiteView::query()->count());
    }

    public function test_signed_in_views_are_associated_with_the_account(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user, 'sanctum')
            ->withHeader('User-Agent', 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 Version/17.0 Safari/605.1.15')
            ->postJson('/api/v1/analytics/view', ['path' => '/', 'visitor_id' => 'visitor-signed-123'])
            ->assertNoContent();

        $this->assertSame($user->id, SiteView::query()->firstOrFail()->user_id);
    }

    public function test_analytics_dashboard_is_restricted_to_super_and_platform_admins(): void
    {
        $superAdmin = User::factory()->create();
        RoleAssignment::factory()->for($superAdmin)->create(['role' => Role::SuperAdmin->value, 'scope_type' => RoleScope::Global->value, 'scope_id' => '*']);
        $platformAdmin = User::factory()->create();
        RoleAssignment::factory()->for($platformAdmin)->create(['role' => Role::PlatformAdmin->value, 'scope_type' => RoleScope::Global->value, 'scope_id' => '*']);
        $organizer = User::factory()->create();
        RoleAssignment::factory()->for($organizer)->create(['role' => Role::Organizer->value, 'scope_type' => RoleScope::Global->value, 'scope_id' => '*']);
        $plain = User::factory()->create();

        SiteView::query()->create(['path' => '/', 'visitor_id' => 'visitor-dash-1', 'device' => 'mobile', 'browser' => 'Chrome', 'os' => 'Android', 'viewed_at' => now()]);
        SiteView::query()->create(['path' => '/leaderboard', 'visitor_id' => 'visitor-dash-2', 'device' => 'desktop', 'browser' => 'Firefox', 'os' => 'Linux', 'referrer_host' => 'google.com', 'viewed_at' => now()]);
        SiteView::query()->create(['path' => '/', 'visitor_id' => 'visitor-dash-2', 'device' => 'desktop', 'browser' => 'Firefox', 'os' => 'Linux', 'viewed_at' => now()]);

        $this->actingAs($superAdmin, 'sanctum')->getJson('/api/v1/manage/analytics?days=7')
            ->assertOk()
            ->assertJsonPath('data.range_days', 7)
            ->assertJsonPath('data.overview.views_total', 3)
            ->assertJsonPath('data.overview.visitors_total', 2)
            ->assertJsonPath('data.overview.views_today', 3)
            ->assertJsonPath('data.overview.views_7d', 3)
            ->assertJsonCount(7, 'data.daily')
            ->assertJsonPath('data.top_pages.0.path', '/')
            ->assertJsonPath('data.top_pages.0.views', 2)
            ->assertJsonPath('data.top_pages.0.visitors', 2)
            ->assertJsonPath('data.platform.users_total', 4)
            ->assertJsonPath('data.platform.admins_total', 2)
            ->assertJsonStructure(['data' => ['recent_views', 'recent_users', 'recent_activity', 'sources', 'devices', 'browsers', 'operating_systems', 'countries']]);

        $this->actingAs($platformAdmin, 'sanctum')->getJson('/api/v1/manage/analytics')->assertOk();
        $this->actingAs($organizer, 'sanctum')->getJson('/api/v1/manage/analytics')->assertForbidden();
        $this->actingAs($plain, 'sanctum')->getJson('/api/v1/manage/analytics')->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/manage/analytics')->assertUnauthorized();
        $this->actingAs($superAdmin, 'sanctum')->getJson('/api/v1/manage/analytics?days=60')->assertUnprocessable();
    }

    public function test_super_admin_can_be_granted_to_an_existing_account_and_is_returned_by_auth(): void
    {
        $user = User::factory()->create(['email' => 'owner@example.com']);

        $this->artisan('arewavanta:grant-super-admin', ['email' => 'OWNER@example.com'])->assertSuccessful();
        $user->refresh();
        $this->assertTrue($user->isSuperAdmin());
        $this->assertTrue($user->isPlatformAdmin());
        $this->assertDatabaseHas('audit_logs', ['action' => 'super_admin_granted', 'entity_id' => (string) $user->id]);

        $this->actingAs($user, 'sanctum')->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonFragment(['role' => Role::SuperAdmin->value]);
        $this->artisan('arewavanta:grant-super-admin', ['email' => 'missing@example.com'])->assertFailed();
    }
}
