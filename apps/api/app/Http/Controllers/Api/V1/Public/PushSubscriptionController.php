<?php

namespace App\Http\Controllers\Api\V1\Public;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Anyone can turn on alerts on their device. If they are signed in the device is remembered as theirs,
 * which is how a captain's phone is told apart from everyone else's.
 */
final class PushSubscriptionController extends Controller
{
    public function config(): JsonResponse
    {
        return response()->json(['data' => ['public_key' => config('services.web_push.public_key')]], headers: ['Cache-Control' => 'public, max-age=300']);
    }

    public function subscribe(Request $request): JsonResponse
    {
        $data = $request->validate(['endpoint' => ['required', 'url', 'max:2048'], 'keys.p256dh' => ['required', 'string', 'max:255'], 'keys.auth' => ['required', 'string', 'max:255']]);
        $host = strtolower((string) parse_url($data['endpoint'], PHP_URL_HOST));
        $allowed = ['fcm.googleapis.com', 'updates.push.services.mozilla.com', 'web.push.apple.com', 'notify.windows.com'];
        $ok = parse_url($data['endpoint'], PHP_URL_SCHEME) === 'https' && collect($allowed)->contains(fn ($domain) => $host === $domain || str_ends_with($host, '.'.$domain));
        if (! $ok) {
            throw ValidationException::withMessages(['endpoint' => 'This browser push service is not supported.']);
        }
        $hash = hash('sha256', $data['endpoint']);
        $userId = $request->user('sanctum')?->id;
        $existing = DB::table('public_push_subscriptions')->where('endpoint_hash', $hash)->first();
        DB::table('public_push_subscriptions')->updateOrInsert(['endpoint_hash' => $hash], [
            'user_id' => $userId ?? $existing?->user_id, 'endpoint' => $data['endpoint'], 'public_key' => $data['keys']['p256dh'], 'auth_token' => $data['keys']['auth'],
            'updated_at' => now(), 'created_at' => $existing->created_at ?? now(),
        ]);

        return response()->json(['data' => ['subscribed' => true]]);
    }

    public function unsubscribe(Request $request): JsonResponse
    {
        $data = $request->validate(['endpoint' => ['required', 'string', 'max:2048']]);
        DB::table('public_push_subscriptions')->where('endpoint_hash', hash('sha256', $data['endpoint']))->delete();

        return response()->json(status: 204);
    }
}
