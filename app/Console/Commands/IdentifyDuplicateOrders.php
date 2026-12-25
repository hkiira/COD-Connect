<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use App\Models\Order;
use Carbon\Carbon;

class IdentifyDuplicateOrders extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'orders:identify-duplicates {--minutes=5 : The time window in minutes to consider orders as duplicates} {--account= : Scope duplicate detection to a single account_id} {--remove : Automatically remove the identified duplicate orders if their status is 1, 2, 3, or 4}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Identify and optionally remove duplicate orders based on phone number and products within a specific time window';

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle()
    {
        $minutes = $this->option('minutes');
        $remove = $this->option('remove');
        $accountId = $this->option('account');

        $this->info("Searching for duplicate orders created within {$minutes} minutes of each other...");
        if ($accountId !== null && $accountId !== '') {
            $this->info("Scoped to account_id: " . (int) $accountId);
        }
        if ($remove) {
            $this->warn("WARNING: The --remove flag is set. Duplicate orders with status 1, 2, 3, or 4 (and no pickup/shipment) will be DELETED.");
            if (!$this->option('no-interaction') && !$this->confirm('Do you wish to continue?')) {
                return 0;
            }
        }

        try {
            // Get all orders with their phones and products, ordered by creation date
            // Chunking to avoid memory exhaustion
            $orders = collect();
            $query = Order::with(['phones', 'orderPvas'])->orderBy('created_at', 'desc');
            if ($accountId !== null && $accountId !== '') {
                $query->where('account_id', (int) $accountId);
            }
            $query->take(5000)->get()->each(function ($order) use (&$orders) {
                $orders->push($order);
            });
            $orders = $orders->sortBy('created_at')->values();
        } catch (\Exception $e) {
            $this->error("Error fetching orders: " . $e->getMessage());
            return 1;
        }

        $duplicates = [];
        $processedIds = [];

        // Always partition by account_id so cross-tenant duplicates can never match
        foreach ($orders->groupBy('account_id') as $accountOrders) {
            $accountOrders = $accountOrders->sortBy('created_at')->values();

            foreach ($accountOrders as $order) {
                if (in_array($order->id, $processedIds, true)) {
                    continue;
                }

                $phoneTitles = $order->phones->pluck('title')->toArray();
                if (empty($phoneTitles)) {
                    continue;
                }

                $productIds = $order->orderPvas->pluck('product_variation_attribute_id')->sort()->values()->toArray();

                // Find potential duplicates for this order within the same account
                $timeWindowEnd = Carbon::parse($order->created_at)->addMinutes($minutes);

                $potentialDuplicates = $accountOrders->where('id', '!=', $order->id)
                    ->where('created_at', '>=', $order->created_at)
                    ->where('created_at', '<=', $timeWindowEnd);

                $currentDuplicates = [];

                foreach ($potentialDuplicates as $potentialDuplicate) {
                    if (in_array($potentialDuplicate->id, $processedIds, true)) {
                        continue;
                    }

                    $potentialPhoneTitles = $potentialDuplicate->phones->pluck('title')->toArray();
                    $potentialProductIds = $potentialDuplicate->orderPvas->pluck('product_variation_attribute_id')->sort()->values()->toArray();

                    // Check if they share at least one phone number and have the exact same products
                    if (!empty(array_intersect($phoneTitles, $potentialPhoneTitles)) && $productIds === $potentialProductIds) {
                        $currentDuplicates[] = $potentialDuplicate;
                        $processedIds[] = $potentialDuplicate->id;
                    }
                }

                if (!empty($currentDuplicates)) {
                    $processedIds[] = $order->id;
                    $duplicates[] = [
                        'original' => $order,
                        'duplicates' => $currentDuplicates
                    ];
                }
            }
        }

        if (empty($duplicates)) {
            $this->info("No duplicate orders found.");
            return 0;
        }

        $this->warn("Found " . count($duplicates) . " sets of duplicate orders:");

        $removedCount = 0;

        foreach ($duplicates as $index => $set) {
            $this->line("--- Set " . ($index + 1) . " ---");
            $this->info("Original Order ID: {$set['original']->id} | Code: {$set['original']->code} | Created: {$set['original']->created_at} | Status: {$set['original']->order_status_id}");
            
            foreach ($set['duplicates'] as $dup) {
                $statusMsg = "Status: {$dup->order_status_id}";
                
                if ($remove && !empty($dup->pickup_id)) {
                    $statusMsg .= " -> [SKIPPED: Linked to pickup #{$dup->pickup_id}]";
                } elseif ($remove && !empty($dup->shipment_id)) {
                    $statusMsg .= " -> [SKIPPED: Linked to shipment #{$dup->shipment_id}]";
                } elseif ($remove && in_array($dup->order_status_id, [1, 2, 3, 4])) {
                    DB::transaction(function () use ($dup) {
                        $dup->orderPvas()->delete();
                        $dup->delete();
                    });
                    $statusMsg .= " -> [DELETED]";
                    $removedCount++;
                } elseif ($remove) {
                    $statusMsg .= " -> [SKIPPED: Status not 1, 2, 3, or 4]";
                }

                $this->error("  Duplicate Order ID: {$dup->id} | Code: {$dup->code} | Created: {$dup->created_at} | {$statusMsg}");
            }
        }

        if ($remove) {
            $this->info("Successfully removed {$removedCount} duplicate orders.");
        }

        return 0;
    }
}
