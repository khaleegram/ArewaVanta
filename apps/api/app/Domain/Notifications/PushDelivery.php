<?php

namespace App\Domain\Notifications;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;

/**
 * Sends one web-push payload to a set of stored device subscriptions and removes the ones the push
 * service says are gone. Subscriptions live in two tables: signed-in organizers' devices and the
 * public ones anyone can add.
 */
class PushDelivery
{
    public const TABLES = ['admin_push_subscriptions', 'public_push_subscriptions'];

    public function configured(): bool
    {
        return (bool) (config('services.web_push.public_key') && config('services.web_push.private_key') && config('services.web_push.subject'));
    }

    /**
     * Every stored device with the user it belongs to (null for anonymous ones), one row per endpoint.
     *
     * @return Collection<int, object{table: string, id: int, user_id: int|null, endpoint: string, public_key: string, auth_token: string}>
     */
    public function devices(): Collection
    {
        $all = collect();
        foreach (self::TABLES as $table) {
            foreach (DB::table($table)->get() as $row) {
                $all->push((object) ['table' => $table, 'id' => $row->id, 'user_id' => $row->user_id, 'endpoint' => $row->endpoint, 'public_key' => $row->public_key, 'auth_token' => $row->auth_token]);
            }
        }

        // A device can sit in both tables; keep the one that knows its user.
        return $all->sortBy(fn (object $d): int => $d->user_id === null ? 1 : 0)->unique('endpoint')->values();
    }

    /**
     * @param  iterable<object>  $devices
     * @param  array<string, mixed>  $payload
     * @return int how many pushes the push services accepted
     */
    public function send(iterable $devices, array $payload): int
    {
        if (! $this->configured()) {
            return 0;
        }
        $accepted = 0;
        try {
            $push = new WebPush(['VAPID' => ['subject' => config('services.web_push.subject'), 'publicKey' => config('services.web_push.public_key'), 'privateKey' => config('services.web_push.private_key')]], ['TTL' => 3600, 'urgency' => 'high']);
            $json = json_encode($payload, JSON_THROW_ON_ERROR);
            foreach ($devices as $device) {
                try {
                    $subscription = Subscription::create(['endpoint' => $device->endpoint, 'keys' => ['p256dh' => $device->public_key, 'auth' => $device->auth_token], 'contentEncoding' => 'aes128gcm']);
                    $result = $push->sendOneNotification($subscription, $json);
                    if ($result->isSuccess()) {
                        $accepted++;
                    }
                    if ($result->isSubscriptionExpired()) {
                        DB::table($device->table)->where('id', $device->id)->delete();
                    }
                } catch (\Throwable $error) {
                    report($error);
                }
            }
        } catch (\Throwable $error) {
            report($error);
        }

        return $accepted;
    }
}
