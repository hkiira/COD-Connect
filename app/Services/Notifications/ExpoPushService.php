<?php

namespace App\Services\Notifications;

use App\Models\NotificationPushToken;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Dispatches near-instant native push notifications via the Expo Push API.
 * Uses after-response execution during HTTP requests so the user response is never blocked,
 * while delivering in sub-second latency without requiring a permanent queue worker on aaPanel.
 */
class ExpoPushService
{
    private const DEFAULT_URL = 'https://exp.host/--/api/v2/push/send';
    private const CHUNK_SIZE = 100;
    private const TIMEOUT_SECONDS = 4;

    /**
     * @param  array<int, array<string, mixed>>  $messages
     */
    public function dispatch(array $messages): void
    {
        if ($messages === []) {
            return;
        }

        // In CLI/cron/tests execute immediately; in HTTP requests flush after response is sent.
        if (app()->runningInConsole()) {
            $this->sendBatch($messages);

            return;
        }

        app()->terminating(function () use ($messages) {
            $this->sendBatch($messages);
        });
    }

    /**
     * Sends Expo push notification payloads in batches of up to 100 and deactivates tokens
     * reported as DeviceNotRegistered by Expo.
     *
     * @param  array<int, array<string, mixed>>  $messages
     * @return array{sent: int, deactivated: int, failed: int}
     */
    public function sendBatch(array $messages): array
    {
        $summary = ['sent' => 0, 'deactivated' => 0, 'failed' => 0];
        if ($messages === []) {
            return $summary;
        }

        $url = (string) config('services.expo_push.url', self::DEFAULT_URL);
        $accessToken = config('services.expo_push.access_token');

        foreach (array_chunk(array_values($messages), self::CHUNK_SIZE) as $chunk) {
            try {
                $request = Http::timeout(self::TIMEOUT_SECONDS)
                    ->acceptJson()
                    ->asJson();

                if (is_string($accessToken) && $accessToken !== '') {
                    $request = $request->withToken($accessToken);
                }

                $response = $request->post($url, $chunk);
                if (! $response->successful()) {
                    $summary['failed'] += count($chunk);
                    Log::warning('Expo push delivery returned non-2xx response.', [
                        'status' => $response->status(),
                        'body' => mb_substr((string) $response->body(), 0, 500),
                    ]);
                    continue;
                }

                $tickets = $response->json('data');
                if (! is_array($tickets)) {
                    $summary['sent'] += count($chunk);
                    continue;
                }

                $deadTokens = [];
                foreach ($tickets as $idx => $ticket) {
                    $status = $ticket['status'] ?? 'ok';
                    if ($status === 'ok') {
                        $summary['sent']++;
                        continue;
                    }

                    $summary['failed']++;
                    $errorCode = $ticket['details']['error'] ?? null;
                    if ($errorCode === 'DeviceNotRegistered' && isset($chunk[$idx]['to'])) {
                        $deadTokens[] = (string) $chunk[$idx]['to'];
                    }
                }

                if ($deadTokens !== [] && Schema::hasTable('notification_push_tokens')) {
                    $updated = NotificationPushToken::query()
                        ->whereIn('token', array_values(array_unique($deadTokens)))
                        ->update(['is_active' => false]);
                    $summary['deactivated'] += (int) $updated;
                }
            } catch (\Throwable $e) {
                $summary['failed'] += count($chunk);
                Log::warning('Expo push delivery failed: ' . $e->getMessage());
            }
        }

        return $summary;
    }
}
