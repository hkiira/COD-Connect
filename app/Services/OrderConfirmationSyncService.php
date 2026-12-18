<?php

namespace App\Services;

use App\Http\Controllers\AsapDeliveryController;
use App\Http\Controllers\CathedisController;
use App\Models\AccountCarrier;
use App\Models\AccountUser;
use App\Models\Order;
use App\Models\OrderSyncSetting;
use App\Models\Pickup;
use App\Models\Warehouse;
use App\Support\Orders\OrderStatus;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Configuration and fulfillment for sending a newly confirmed order to a carrier.
 *
 * The existing carrier integrations are pickup-based. To keep the normal stock and
 * logistics flow intact, an automatic confirmation creates a preparation pickup,
 * then the external call is performed after the order transaction commits.
 */
class OrderConfirmationSyncService
{
    public const CATHEDIS_CARRIER_ID = 19;
    public const ASAP_CARRIER_ID = 22;

    /** Carriers for which the application can create a remote order automatically. */
    public static function supportedCarrierIds(): array
    {
        return [
            self::CATHEDIS_CARRIER_ID,
            self::ASAP_CARRIER_ID,
            AfraShippingClient::carrierId(),
        ];
    }

    /** Settings page payload, scoped to one account. */
    public function pageData(int $accountId): array
    {
        $settings = OrderSyncSetting::firstOrCreate(
            ['account_id' => $accountId],
            ['enabled' => false]
        );

        $carriers = AccountCarrier::query()
            ->where('account_id', $accountId)
            ->where('statut', 1)
            ->with('carrier')
            ->get()
            ->filter(fn (AccountCarrier $link) => $link->carrier !== null)
            ->map(fn (AccountCarrier $link) => $this->carrierOption($link))
            ->values();

        $selected = $settings->carrier_id
            ? $carriers->firstWhere('id', (int) $settings->carrier_id)
            : null;

        return [
            'enabled' => (bool) $settings->enabled,
            'carrier_id' => $settings->carrier_id,
            'carrier' => $selected,
            'carriers' => $carriers,
        ];
    }

    /** Validate and persist the account's confirmation synchronization settings. */
    public function save(int $accountId, bool $enabled, ?int $carrierId): array
    {
        if ($enabled) {
            if (!$carrierId) {
                abort(422, 'Choisissez un transporteur pour activer la synchronisation.');
            }

            $option = $this->accountCarrierOption($accountId, $carrierId);
            if (!$option || !$option['supported']) {
                abort(422, 'Ce transporteur ne prend pas en charge la synchronisation automatique.');
            }
            if (!$option['ready']) {
                abort(422, $option['reason'] ?? 'La configuration de ce transporteur est incomplète.');
            }
        }

        OrderSyncSetting::updateOrCreate(
            ['account_id' => $accountId],
            [
                'enabled' => $enabled,
                // Keep the last choice while disabled so re-enabling is one click.
                'carrier_id' => $carrierId ?: null,
            ]
        );

        return $this->pageData($accountId);
    }

    /**
     * Called while the confirmation transaction is open. It creates the local
     * preparation pickup and returns its id; the remote request is queued later.
     */
    public function prepare(Order $order, int $actorId): ?int
    {
        if ((int) $order->order_status_id !== OrderStatus::CONFIRMED
            || $order->pickup_id
            || $order->shipping_code
            || ($order->type ?? 'sale') !== 'sale') {
            return null;
        }

        $settings = OrderSyncSetting::where('account_id', $order->account_id)->first();
        if (!$settings?->enabled || !$settings->carrier_id) {
            return null;
        }

        $option = $this->accountCarrierOption((int) $order->account_id, (int) $settings->carrier_id);
        if (!$option || !$option['ready']) {
            Log::warning('Automatic order synchronization skipped: carrier is not ready.', [
                'order_id' => $order->id,
                'account_id' => $order->account_id,
                'carrier_id' => $settings->carrier_id,
            ]);

            return null;
        }

        $warehouseId = $order->warehouse_id ?: Warehouse::where('account_id', $order->account_id)
            ->where('statut', 1)
            ->orderBy('id')
            ->value('id');
        if (!$warehouseId) {
            Log::warning('Automatic order synchronization skipped: no active warehouse.', [
                'order_id' => $order->id,
                'account_id' => $order->account_id,
            ]);

            return null;
        }

        $accountUserId = AccountUser::where('id', $actorId)
            ->where('account_id', $order->account_id)
            ->value('id')
            ?: AccountUser::where('account_id', $order->account_id)->where('statut', 1)->value('id');
        if (!$accountUserId) {
            Log::warning('Automatic order synchronization skipped: no account user.', ['order_id' => $order->id]);

            return null;
        }

        $pickup = Pickup::create([
            'code' => $this->pickupCode((int) $order->account_id),
            'title' => 'Synchronisation automatique',
            'comment' => 'Créé automatiquement à la confirmation de la commande.',
            'warehouse_id' => $warehouseId,
            'carrier_id' => $settings->carrier_id,
            'statut' => 0,
            'account_user_id' => $accountUserId,
        ]);

        // A preparation pickup is the same business transition as the manual flow.
        $order->update([
            'pickup_id' => $pickup->id,
            'order_status_id' => OrderStatus::IN_PREPARATION,
        ]);
        $order->orderPvas()
            ->where('order_status_id', OrderStatus::CONFIRMED)
            ->update(['order_status_id' => OrderStatus::IN_PREPARATION]);

        app(\App\Services\StockMovementService::class)->syncPickupExitMovement($pickup);

        return (int) $pickup->id;
    }

    /** Perform the external request for a prepared pickup. Called from a queue job. */
    public function synchronizePickup(int $accountId, int $pickupId, int $actorId): void
    {
        $pickup = Pickup::with('orders')
            ->where('id', $pickupId)
            ->whereHas('accountUser', fn ($query) => $query->where('account_id', $accountId))
            ->first();

        if (!$pickup) {
            Log::warning('Automatic order synchronization skipped: pickup not found.', [
                'account_id' => $accountId,
                'pickup_id' => $pickupId,
            ]);

            return;
        }

        $carrierId = (int) $pickup->carrier_id;
        if ($carrierId === self::ASAP_CARRIER_ID) {
            app(AsapDeliveryController::class)->pickup($pickupId);

            return;
        }

        if ($carrierId === self::CATHEDIS_CARRIER_ID) {
            app(CathedisController::class)->import($pickupId);

            return;
        }

        if ($carrierId === AfraShippingClient::carrierId()) {
            $client = $this->client($accountId);
            $client->link();
            $service = app(AfraShippingService::class);
            foreach ($pickup->orders as $order) {
                $service->create($order, $actorId, $client);
            }

            return;
        }

        Log::warning('Automatic order synchronization skipped: unsupported carrier.', [
            'account_id' => $accountId,
            'pickup_id' => $pickupId,
            'carrier_id' => $carrierId,
        ]);
    }

    private function pickupCode(int $accountId): string
    {
        return \App\Http\Controllers\DefaultCodeController::getAccountCode('Pickup', $accountId)
            ?? 'AUTO-PICKUP-' . $accountId . '-' . Str::upper(Str::random(8));
    }

    private function carrierOption(AccountCarrier $link): array
    {
        $carrier = $link->carrier;
        $supported = in_array((int) $link->carrier_id, self::supportedCarrierIds(), true);
        $ready = $supported && $this->credentialsReady($link);

        return [
            'id' => (int) $link->carrier_id,
            'title' => $carrier?->title ?: ('Transporteur #' . $link->carrier_id),
            'supported' => $supported,
            'ready' => $ready,
            'connected' => true,
            'reason' => $supported ? ($ready ? null : $this->notReadyReason($link)) : 'Intégration automatique non disponible.',
        ];
    }

    private function accountCarrierOption(int $accountId, int $carrierId): ?array
    {
        $link = AccountCarrier::where('account_id', $accountId)
            ->where('carrier_id', $carrierId)
            ->where('statut', 1)
            ->with('carrier')
            ->first();

        return $link ? $this->carrierOption($link) : null;
    }

    private function credentialsReady(AccountCarrier $link): bool
    {
        return match ((int) $link->carrier_id) {
            self::ASAP_CARRIER_ID => true,
            self::CATHEDIS_CARRIER_ID => (bool) ($link->username && $link->password),
            AfraShippingClient::carrierId() => (bool) ($link->username && $link->password),
            default => false,
        };
    }

    private function notReadyReason(AccountCarrier $link): string
    {
        return match ((int) $link->carrier_id) {
            self::CATHEDIS_CARRIER_ID => 'Ajoutez les identifiants Cathedis dans la fiche du transporteur.',
            AfraShippingClient::carrierId() => 'Configurez le compte Afra Delivery avant de l’activer.',
            default => 'La configuration du transporteur est incomplète.',
        };
    }
}
