<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessWooCommerceWebhookJob;
use App\Models\WooCommerce\Store;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Handles incoming webhooks from WordPress/WooCommerce.
 *
 * Enforces strict HMAC-SHA256 verification via the `X-WC-Webhook-Signature` header
 * computed over the raw request body using `$store->webhook_secret ?: $store->consumer_secret`.
 * Query/body secret parameters are strictly rejected.
 * Accepted events are dispatched asynchronously to ProcessWooCommerceWebhookJob (202 Accepted).
 */
class WooCommerceWebhookController extends Controller
{
    /**
     * Lists active stores matching the provided header-only secret/signature (and optional site_url).
     * Rejects query/body secret parameters immediately.
     */
    public function discover(Request $request): JsonResponse
    {
        if ($this->hasForbiddenSecretParameter($request)) {
            return response()->json([
                'statut' => 0,
                'message' => 'Passing secrets in query or body parameters is forbidden.',
            ], 403);
        }

        $signature = $request->header('X-WC-Webhook-Signature');
        $providedSecret = $request->header('X-WC-Secret') ?: $request->bearerToken();

        if (! $signature && ! $providedSecret) {
            return response()->json([
                'statut' => 0,
                'message' => 'Missing X-WC-Webhook-Signature or X-WC-Secret header.',
            ], 401);
        }

        $rawBody = $request->getContent();
        $siteUrl = $request->input('site_url');
        $siteHost = $siteUrl ? parse_url((string) $siteUrl, PHP_URL_HOST) : null;
        $globalSecret = config('services.woocommerce.webhook_secret');

        $stores = Store::withoutGlobalScopes()
            ->where('is_active', true)
            ->get()
            ->filter(function (Store $store) use ($signature, $providedSecret, $rawBody, $globalSecret, $siteHost) {
                $storeSecret = (string) ($store->webhook_secret ?: $store->consumer_secret);

                if ($signature) {
                    $matches = $this->verifyHmac($rawBody, $storeSecret, $signature)
                        || ($globalSecret && $this->verifyHmac($rawBody, (string) $globalSecret, $signature));
                } else {
                    $matches = ($storeSecret !== '' && hash_equals($storeSecret, (string) $providedSecret))
                        || ($store->consumer_secret && hash_equals((string) $store->consumer_secret, (string) $providedSecret))
                        || ($globalSecret && hash_equals((string) $globalSecret, (string) $providedSecret));
                }

                if (! $matches) {
                    return false;
                }

                if ($siteHost) {
                    $storeHost = parse_url((string) $store->base_url, PHP_URL_HOST);
                    if ($storeHost && strcasecmp($storeHost, $siteHost) !== 0) {
                        return false;
                    }
                }

                return true;
            })
            ->map(fn (Store $s) => [
                'id' => $s->id,
                'name' => $s->name,
                'base_url' => $s->base_url,
            ])
            ->values();

        return response()->json([
            'statut' => 1,
            'data' => $stores,
        ]);
    }

    public function handle(Request $request, $id): JsonResponse
    {
        if ($this->hasForbiddenSecretParameter($request)) {
            return response()->json([
                'statut' => 0,
                'message' => 'Passing secrets in query or body parameters is forbidden. Use X-WC-Webhook-Signature header.',
            ], 403);
        }

        $store = Store::withoutGlobalScopes()->where('is_active', true)->find($id);
        if (! $store) {
            return response()->json(['statut' => 0, 'message' => 'Store not found or inactive.'], 404);
        }

        $signature = $request->header('X-WC-Webhook-Signature');
        if (! $signature) {
            return response()->json(['statut' => 0, 'message' => 'Missing X-WC-Webhook-Signature header.'], 401);
        }

        $secret = (string) ($store->webhook_secret ?: $store->consumer_secret);
        if ($secret === '' || ! $this->verifyHmac($request->getContent(), $secret, $signature)) {
            return response()->json(['statut' => 0, 'message' => 'Unauthorized: invalid webhook signature.'], 403);
        }

        // Handle WooCommerce ping probes (webhook_id with ping/empty payload)
        if ($this->isPingProbe($request)) {
            return response()->json([
                'statut' => 1,
                'message' => "Webhook ping acknowledged for store: {$store->name}",
                'store' => [
                    'id' => $store->id,
                    'name' => $store->name,
                ],
            ], 200);
        }

        $topic = strtolower(trim((string) ($request->header('X-WC-Webhook-Topic') ?: 'order.created')));
        $wcOrderId = (int) ($request->input('id') ?: $request->input('wc_order_id'));

        if (! $wcOrderId) {
            return response()->json(['statut' => 0, 'message' => 'Missing order ID (id or wc_order_id).'], 422);
        }

        $payload = $request->json()->all();
        if (! is_array($payload) || empty($payload)) {
            $payload = $request->all();
        }

        ProcessWooCommerceWebhookJob::dispatch(
            storeId: (int) $store->id,
            wcOrderId: $wcOrderId,
            topic: $topic,
            payload: $payload,
        );

        return response()->json([
            'statut' => 1,
            'message' => 'Webhook accepted for processing.',
            'topic' => $topic,
            'wc_order_id' => $wcOrderId,
        ], 202);
    }

    private function verifyHmac(string $rawBody, string $secret, string $providedSignature): bool
    {
        if ($secret === '' || $providedSignature === '') {
            return false;
        }

        $expected = base64_encode(hash_hmac('sha256', $rawBody, $secret, true));

        return hash_equals($expected, trim($providedSignature));
    }

    private function hasForbiddenSecretParameter(Request $request): bool
    {
        return $request->query->has('secret')
            || $request->request->has('secret')
            || ($request->isJson() && array_key_exists('secret', $request->json()->all()));
    }

    private function isPingProbe(Request $request): bool
    {
        $topic = strtolower(trim((string) $request->header('X-WC-Webhook-Topic', '')));
        if ($topic === 'action.woocommerce_webhook_ping' || $topic === 'ping') {
            return true;
        }

        if ($request->boolean('ping') || $request->boolean('test') || $request->input('wc_order_id') === 'test') {
            return true;
        }

        $hasOrderId = (bool) ($request->input('id') || $request->input('wc_order_id'));
        if ($request->has('webhook_id') && ! $hasOrderId) {
            return true;
        }

        return false;
    }
}
