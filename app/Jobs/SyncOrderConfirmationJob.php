<?php

namespace App\Jobs;

use App\Services\OrderConfirmationSyncService;
use App\Support\AccountContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class SyncOrderConfirmationJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;
    public int $timeout = 300;

    public function __construct(
        public int $accountId,
        public ?int $pickupId,
        public int $actorId,
        public ?int $orderId = null,
    ) {
        $this->onConnection('database');
        $this->onQueue('order-sync');
    }

    public function handle(OrderConfirmationSyncService $service): void
    {
        AccountContext::run($this->accountId, function () use ($service) {
            if ($this->orderId) {
                $service->synchronizeOrder($this->accountId, $this->orderId, $this->actorId);
                return;
            }

            if ($this->pickupId) {
                $service->synchronizePickup($this->accountId, $this->pickupId, $this->actorId);
            }
        });
    }
}
