<?php

namespace App\Domain\Analytics;

use App\Enums\Role;
use App\Enums\RoleScope;
use App\Models\AuditLog;
use App\Models\Clan;
use App\Models\CompetitionEvent;
use App\Models\DayRegistration;
use App\Models\DayRoom;
use App\Models\Player;
use App\Models\SiteView;
use App\Models\Squad;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

final class SiteAnalytics
{
    private const EXCLUDED_PATHS = ['/manage', '/sign-in', '/create-account', '/forgot-password', '/reset-password', '/captain-invite', '/competition-organizer-invite', '/assistant'];

    public function record(Request $request): ?SiteView
    {
        $path = $this->normalizePath($request->input('path', '/'));
        if ($path === null || $this->isExcluded($path)) {
            return null;
        }
        [$device, $browser, $os, $bot] = $this->classify((string) $request->userAgent());
        if ($bot) {
            return null;
        }
        $userId = null;
        try {
            $userId = $request->user('sanctum')?->id;
        } catch (\Throwable) {
            // A public page view never fails because of a stale or malformed token.
        }

        return SiteView::query()->create([
            'path' => $path,
            'visitor_id' => $this->visitorId($request),
            'referrer_host' => $this->referrerHost($request),
            'user_id' => $userId,
            'device' => $device,
            'browser' => $browser,
            'os' => $os,
            'country' => $this->country($request),
            'viewed_at' => now(),
        ]);
    }

    /** @return array<string, mixed> */
    public function dashboard(int $days = 30): array
    {
        $days = max(7, min(90, $days));
        $timezone = 'Africa/Lagos';
        $now = CarbonImmutable::now($timezone);
        $rangeStart = $now->subDays($days - 1)->startOfDay();
        $todayStart = $now->startOfDay();
        $todayEnd = $now->endOfDay();
        $weekStart = $now->subDays(6)->startOfDay();
        $monthStart = $now->subDays(29)->startOfDay();

        $daily = [];
        for ($i = 0; $i < $days; $i++) {
            $day = $rangeStart->addDays($i);
            $daily[$day->toDateString()] = ['date' => $day->toDateString(), 'label' => $day->format('D j M'), 'views' => 0, 'visitors' => 0];
        }

        $rows = SiteView::query()->where('viewed_at', '>=', $rangeStart->utc())
            ->get(['path', 'visitor_id', 'referrer_host', 'device', 'browser', 'os', 'country', 'viewed_at']);

        $dayVisitors = [];
        $rangeVisitors = [];
        $pageCounts = [];
        $pageVisitors = [];
        $sourceCounts = [];
        $deviceCounts = ['desktop' => 0, 'mobile' => 0, 'tablet' => 0];
        $browserCounts = [];
        $osCounts = [];
        $countryCounts = [];

        foreach ($rows as $view) {
            $date = $view->viewed_at->timezone($timezone)->toDateString();
            if (! isset($daily[$date])) {
                continue;
            }
            $visitor = $view->visitor_id !== '' ? $view->visitor_id : 'unknown';
            $daily[$date]['views']++;
            $dayVisitors[$date][$visitor] = true;
            $rangeVisitors[$visitor] = true;

            $path = $view->path !== '' ? $view->path : '/';
            $pageCounts[$path] = ($pageCounts[$path] ?? 0) + 1;
            $pageVisitors[$path][$visitor] = true;

            $source = $view->referrer_host ?: 'Direct';
            $sourceCounts[$source] = ($sourceCounts[$source] ?? 0) + 1;

            $device = $view->device ?: 'desktop';
            $deviceCounts[$device] = ($deviceCounts[$device] ?? 0) + 1;
            if ($view->browser) {
                $browserCounts[$view->browser] = ($browserCounts[$view->browser] ?? 0) + 1;
            }
            if ($view->os) {
                $osCounts[$view->os] = ($osCounts[$view->os] ?? 0) + 1;
            }
            $country = $view->country ?: 'Unknown';
            $countryCounts[$country] = ($countryCounts[$country] ?? 0) + 1;
        }
        foreach ($daily as $date => &$row) {
            $row['visitors'] = count($dayVisitors[$date] ?? []);
        }
        unset($row);

        arsort($pageCounts);
        $topPages = [];
        foreach (array_slice($pageCounts, 0, 12, true) as $path => $views) {
            $topPages[] = ['path' => $path, 'views' => $views, 'visitors' => count($pageVisitors[$path] ?? [])];
        }

        return [
            'generated_at' => $now->toIso8601String(),
            'timezone' => $timezone,
            'range_days' => $days,
            'overview' => [
                'views_total' => SiteView::query()->count(),
                'visitors_total' => SiteView::query()->distinct()->count('visitor_id'),
                'views_range' => array_sum(array_column($daily, 'views')),
                'visitors_range' => count($rangeVisitors),
                'views_today' => SiteView::query()->whereBetween('viewed_at', [$todayStart->utc(), $todayEnd->utc()])->count(),
                'visitors_today' => SiteView::query()->whereBetween('viewed_at', [$todayStart->utc(), $todayEnd->utc()])->distinct()->count('visitor_id'),
                'views_7d' => SiteView::query()->where('viewed_at', '>=', $weekStart->utc())->count(),
                'visitors_7d' => SiteView::query()->where('viewed_at', '>=', $weekStart->utc())->distinct()->count('visitor_id'),
                'views_30d' => SiteView::query()->where('viewed_at', '>=', $monthStart->utc())->count(),
                'visitors_30d' => SiteView::query()->where('viewed_at', '>=', $monthStart->utc())->distinct()->count('visitor_id'),
                'visitors_online' => SiteView::query()->where('viewed_at', '>=', $now->subMinutes(15)->utc())->distinct()->count('visitor_id'),
            ],
            'daily' => array_values($daily),
            'top_pages' => $topPages,
            'sources' => $this->namedCounts($sourceCounts, 'source'),
            'devices' => $this->onlyPositive($deviceCounts, 'device'),
            'browsers' => $this->namedCounts($browserCounts, 'browser'),
            'operating_systems' => $this->namedCounts($osCounts, 'os'),
            'countries' => $this->namedCounts($countryCounts, 'country'),
            'recent_views' => SiteView::query()->with('user:id,name')->orderByDesc('viewed_at')->orderByDesc('id')->limit(25)->get()
                ->map(static fn (SiteView $view): array => [
                    'id' => $view->id,
                    'path' => $view->path,
                    'viewed_at' => $view->viewed_at?->toIso8601String(),
                    'visitor_id' => $view->visitor_id,
                    'user' => $view->user?->name,
                    'device' => $view->device,
                    'browser' => $view->browser,
                    'os' => $view->os,
                    'source' => $view->referrer_host ?: 'Direct',
                    'country' => $view->country,
                ])->values()->all(),
            'platform' => $this->platformTotals($now, $todayStart),
            'recent_users' => User::query()->with('roleAssignments')->orderByDesc('created_at')->limit(8)->get()
                ->map(static fn (User $user): array => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'created_at' => $user->created_at?->toIso8601String(),
                    'roles' => $user->roleAssignments->pluck('role')->unique()->values()->all(),
                ])->all(),
            'recent_activity' => AuditLog::query()->with('actor:id,name')->orderByDesc('occurred_at')->orderByDesc('id')->limit(10)->get()
                ->map(static fn (AuditLog $log): array => [
                    'id' => $log->id,
                    'action' => $log->action,
                    'entity_type' => $log->entity_type,
                    'entity_id' => $log->entity_id,
                    'actor' => $log->actor?->name,
                    'occurred_at' => $log->occurred_at?->toIso8601String(),
                ])->all(),
        ];
    }

    /** @return array<string, int|string> */
    private function platformTotals(CarbonImmutable $now, CarbonImmutable $todayStart): array
    {
        $weekAgo = $now->subDays(7)->utc();
        $monthAgo = $now->subDays(30)->utc();

        return [
            'users_total' => User::query()->count(),
            'users_new_7d' => User::query()->where('created_at', '>=', $weekAgo)->count(),
            'users_new_30d' => User::query()->where('created_at', '>=', $monthAgo)->count(),
            'admins_total' => User::query()->whereHas('roleAssignments', fn ($query) => $query
                ->whereIn('role', [Role::SuperAdmin->value, Role::PlatformAdmin->value])
                ->where('scope_type', RoleScope::Global->value)->where('scope_id', '*'))->count(),
            'organizers_total' => User::query()->whereHas('roleAssignments', fn ($query) => $query->where('role', Role::Organizer->value))->count(),
            'clans_total' => Clan::query()->count(),
            'squads_total' => Squad::query()->count(),
            'squads_active' => Squad::query()->where('status', 'active')->count(),
            'players_total' => Player::query()->count(),
            'players_active' => Player::query()->where('status', 'active')->count(),
            'events_total' => CompetitionEvent::query()->count(),
            'events_upcoming' => CompetitionEvent::query()->whereHas('days', fn ($query) => $query->whereDate('event_date', '>=', $todayStart->toDateString()))->count(),
            'registrations_total' => DayRegistration::query()->count(),
            'rooms_total' => DayRoom::query()->count(),
        ];
    }

    /** @param array<string, int> $counts @return list<array<string, int|string>> */
    private function namedCounts(array $counts, string $key): array
    {
        arsort($counts);
        $items = [];
        foreach (array_slice($counts, 0, 10, true) as $name => $views) {
            $items[] = [$key => $name, 'views' => $views];
        }

        return $items;
    }

    /** @param array<string, int> $counts @return list<array<string, int|string>> */
    private function onlyPositive(array $counts, string $key): array
    {
        return $this->namedCounts(array_filter($counts, static fn (int $count): bool => $count > 0), $key);
    }

    private function normalizePath(mixed $raw): ?string
    {
        if (! is_string($raw)) {
            return null;
        }
        $raw = trim($raw);
        if ($raw === '') {
            return '/';
        }
        $path = parse_url($raw, PHP_URL_PATH);
        if (! is_string($path) || $path === '') {
            $path = '/';
        }
        if (! str_starts_with($path, '/')) {
            $path = '/'.$path;
        }
        $path = preg_replace('#/+#', '/', $path) ?: $path;
        if (str_contains($path, "\0") || strlen($path) > 512) {
            return null;
        }

        return $path;
    }

    private function isExcluded(string $path): bool
    {
        foreach (self::EXCLUDED_PATHS as $prefix) {
            if ($path === $prefix || str_starts_with($path, $prefix.'/')) {
                return true;
            }
        }

        return false;
    }

    private function visitorId(Request $request): string
    {
        $id = $request->input('visitor_id');
        if (is_string($id) && preg_match('/^[A-Za-z0-9._-]{8,64}$/', $id) === 1) {
            return $id;
        }

        return 'anon_'.substr(hash('sha256', ($request->ip() ?? 'ip').'|'.($request->userAgent() ?? '')), 0, 32);
    }

    private function referrerHost(Request $request): ?string
    {
        $input = $request->input('referrer');
        $value = is_string($input) && trim($input) !== '' ? trim($input) : trim((string) $request->headers->get('referer', ''));
        if ($value === '') {
            return null;
        }
        if (str_starts_with($value, '/')) {
            return null;
        }
        $host = parse_url($value, PHP_URL_HOST);
        if (! is_string($host) || $host === '') {
            return null;
        }
        $host = strtolower($host);
        if (in_array($host, ['arewavanta.com', 'www.arewavanta.com', 'localhost', '127.0.0.1'], true)) {
            return null;
        }

        return substr($host, 0, 255);
    }

    private function country(Request $request): ?string
    {
        foreach (['CF-IPCountry', 'X-Vercel-IP-Country', 'X-Country-Code'] as $header) {
            $value = $request->headers->get($header);
            if (is_string($value) && preg_match('/^[A-Za-z]{2}$/', $value) === 1) {
                return strtoupper($value);
            }
        }

        return null;
    }

    /** @return array{0: string, 1: string, 2: string, 3: bool} */
    private function classify(string $userAgent): array
    {
        $lower = strtolower($userAgent);
        $bot = preg_match('/bot|crawler|spider|slurp|facebookexternalhit|whatsapp|twitterbot|linkedinbot|slackbot|telegrambot|discordbot|pinterest|embedly|vkshare|curl|wget|python-requests|headlesschrome|phantomjs/i', $userAgent) === 1;
        if ($bot) {
            return ['bot', 'Other', 'Other', true];
        }
        if (str_contains($lower, 'ipad') || (str_contains($lower, 'android') && ! str_contains($lower, 'mobile'))) {
            $device = 'tablet';
        } elseif (str_contains($lower, 'mobile') || str_contains($lower, 'iphone') || str_contains($lower, 'ipod') || str_contains($lower, 'android')) {
            $device = 'mobile';
        } else {
            $device = 'desktop';
        }
        $browser = match (true) {
            str_contains($lower, 'edg/'), str_contains($lower, 'edge/') => 'Edge',
            str_contains($lower, 'opr/'), str_contains($lower, 'opera') => 'Opera',
            str_contains($lower, 'chrome/'), str_contains($lower, 'crios/') => 'Chrome',
            str_contains($lower, 'firefox/'), str_contains($lower, 'fxios/') => 'Firefox',
            str_contains($lower, 'safari/') => 'Safari',
            default => 'Other',
        };
        $os = match (true) {
            str_contains($lower, 'iphone'), str_contains($lower, 'ipad'), str_contains($lower, 'ipod') => 'iOS',
            str_contains($lower, 'android') => 'Android',
            str_contains($lower, 'windows') => 'Windows',
            str_contains($lower, 'macintosh'), str_contains($lower, 'mac os x') => 'macOS',
            str_contains($lower, 'linux') => 'Linux',
            default => 'Other',
        };

        return [$device, $browser, $os, false];
    }
}
