<?php

namespace App\Http\Controllers\Api\V1\Manage;

use App\Domain\Analytics\SiteAnalytics;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class AnalyticsController extends Controller
{
    public function __construct(private readonly SiteAnalytics $analytics) {}

    /** Record one public page view from the web app. */
    public function view(Request $request): Response
    {
        $request->validate([
            'path' => ['nullable', 'string', 'max:512'],
            'referrer' => ['nullable', 'string', 'max:512'],
            'visitor_id' => ['nullable', 'string', 'max:64'],
        ]);
        $this->analytics->record($request);

        return response()->noContent()->header('Cache-Control', 'no-store');
    }

    /** Super admin analytics dashboard. */
    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()->isPlatformAdmin(), 403);
        $data = $request->validate(['days' => ['sometimes', 'integer', 'in:7,14,30,90']]);

        return response()->json(['data' => $this->analytics->dashboard((int) ($data['days'] ?? 30))])
            ->header('Cache-Control', 'no-store');
    }
}
