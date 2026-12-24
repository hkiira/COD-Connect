<?php

namespace Tests\Feature;

use App\Models\OrderImportBatch;
use App\Models\OrderImportRow;
use App\Models\User;
use App\Services\OrderImportService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OrderImportRowUpdateTest extends TestCase
{
    use DatabaseTransactions;

    private const EMAIL = 'abder.elachqar@gmail.com';

    private int $accountId;
    private int $accountUserId;
    private int $warehouseId;
    private int $cityId;
    private int $productId;
    private int $pvaId;
    /** @var array<int, int> */
    private array $attributeIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::where('email', self::EMAIL)->first();
        if (! $user || ! ($accountUser = $user->accountUsers()->first())) {
            $this->markTestSkipped('Reference user not available in this database.');
        }

        $this->accountId = (int) $accountUser->account_id;
        $this->accountUserId = (int) $accountUser->id;
        $accountUserIds = DB::table('account_user')->where('account_id', $this->accountId)->pluck('id');

        $warehouseId = DB::table('warehouses')
            ->where('account_id', $this->accountId)
            ->whereNull('deleted_at')
            ->value('id');
        $cityId = DB::table('cities')->whereNull('deleted_at')->value('id');
        $pva = DB::table('product_variation_attribute as pva')
            ->join('products as p', 'p.id', '=', 'pva.product_id')
            ->whereIn('p.account_user_id', $accountUserIds)
            ->where('p.statut', 1)
            ->whereNull('p.deleted_at')
            ->where('pva.statut', '!=', 0)
            ->whereNull('pva.deleted_at')
            ->select('p.id as product_id', 'pva.id as pva_id')
            ->first();

        if (! $warehouseId || ! $cityId || ! $pva) {
            $this->markTestSkipped('Account lacks warehouse, city, or active product PVA.');
        }

        $this->warehouseId = (int) $warehouseId;
        $this->cityId = (int) $cityId;
        $this->productId = (int) $pva->product_id;
        $this->pvaId = (int) $pva->pva_id;

        $variationAttrId = DB::table('product_variation_attribute')
            ->where('id', $this->pvaId)
            ->value('variation_attribute_id');
        if ($variationAttrId) {
            $this->attributeIds = DB::table('variation_attributes')
                ->where('variation_attribute_id', $variationAttrId)
                ->whereNull('deleted_at')
                ->pluck('attribute_id')
                ->map(fn ($id) => (int) $id)
                ->sort()
                ->values()
                ->all();
        }
    }

    private function makeBatch(int $rowCount): array
    {
        $batch = OrderImportBatch::create([
            'account_id' => $this->accountId,
            'created_by_account_user_id' => $this->accountUserId,
            'source' => 'tiktok',
            'original_filename' => 'perf-test.xlsx',
            'headers' => ['name', 'phone'],
            'mapping' => [],
            'mapping_source' => 'manual',
            'defaults' => ['warehouse_id' => $this->warehouseId],
            'status' => OrderImportBatch::STATUS_DRAFT,
        ]);

        $rows = [];
        for ($i = 1; $i <= $rowCount; $i++) {
            $uniquePhone = '06' . str_pad((string) (90000000 + $i + ($rowCount * 100)), 8, '0', STR_PAD_LEFT);
            $rows[] = $batch->rows()->create([
                'row_number' => $i + 1,
                'external_id' => "perf-lead-{$batch->id}-{$i}",
                'raw_data' => ['name' => "Customer {$i}", 'phone' => $uniquePhone],
                'normalized_data' => [
                    'name' => "Customer {$i}",
                    'phone' => $uniquePhone,
                    'address' => '123 Test Street',
                    'city_id' => $this->cityId,
                    'product_id' => $this->productId,
                    'product_variation_attribute_id' => $this->pvaId,
                    'attributes' => $this->attributeIds,
                    'warehouse_id' => $this->warehouseId,
                    'quantity' => 1,
                    'price' => 150,
                    'carrier_price' => 0,
                    'external_id' => "perf-lead-{$batch->id}-{$i}",
                ],
                'product_id' => $this->productId,
                'product_variation_attribute_id' => $this->pvaId,
                'city_id' => $this->cityId,
                'quantity' => 1,
                'price' => 150,
                'status' => OrderImportRow::STATUS_READY,
                'errors' => [],
            ]);
        }

        return [$batch, $rows];
    }

    public function test_update_row_query_count_is_constant_regardless_of_batch_size(): void
    {
        $service = new OrderImportService();

        [$smallBatch, $smallRows] = $this->makeBatch(3);
        [$largeBatch, $largeRows] = $this->makeBatch(25);

        $smallTarget = $smallRows[count($smallRows) - 1];
        $largeTarget = $largeRows[count($largeRows) - 1];

        DB::flushQueryLog();
        DB::enableQueryLog();
        $service->updateRow($smallBatch, $smallTarget, ['name' => 'Edited Small']);
        $smallQueryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $service->updateRow($largeBatch, $largeTarget, ['name' => 'Edited Large']);
        $largeQueryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame(
            $smallQueryCount,
            $largeQueryCount,
            "updateRow() should not scale with batch size: small={$smallQueryCount}, large={$largeQueryCount}"
        );
    }

    public function test_update_row_flags_and_clears_duplicate_status_immediately(): void
    {
        $service = new OrderImportService();
        [$batch, $rows] = $this->makeBatch(3);

        $firstRow = $rows[0];
        $secondRow = $rows[1];
        $dupPhone = $firstRow->normalized_data['phone'];
        $cleanPhone = '0699988877';

        // Introducing a duplicate phone matching row 1 marks row 2 as duplicate.
        $flagged = $service->updateRow($batch, $secondRow, ['phone' => $dupPhone]);
        $this->assertSame(OrderImportRow::STATUS_DUPLICATE, $flagged->status);
        $this->assertTrue(
            collect($flagged->errors)->contains(fn (array $e) => ($e['code'] ?? null) === 'duplicate_phone')
        );

        // Fixing the duplicate phone clears STATUS_DUPLICATE immediately back to STATUS_READY.
        $fixed = $service->updateRow($batch, $flagged, ['phone' => $cleanPhone]);
        $this->assertSame(OrderImportRow::STATUS_READY, $fixed->status);
        $this->assertSame([], $fixed->errors);
    }
}
