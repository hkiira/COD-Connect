<?php

namespace Tests\Feature;

use App\Models\CityAlias;
use App\Models\Customer;
use App\Models\OrderImportBatch;
use App\Models\OrderImportRow;
use App\Models\OrderImportTemplate;
use App\Models\Phone;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * S-CW-6 OrderImport upgrades:
 * - .csv UTF-8 with BOM + , / ; delimiter auto-detection
 * - Shared city_aliases resolution on CSV upload
 * - Saved templates CRUD + apply-template (header-first + index fallback) + upload with template_id
 * - Status filter (?status=error|ready|duplicate|created) & search on GET /api/order-imports/{batch}
 * - Bulk row updates (POST /api/order-imports/{batch}/rows/bulk-update)
 * - Inline customer_trust / blacklist payload per row
 */
class OrderImportUpgradesTest extends TestCase
{
    use DatabaseTransactions;

    private const EMAIL = 'abder.elachqar@gmail.com';

    private int $accountId;
    private int $warehouseId;
    private int $brandSourceId;
    private int $cityId;
    private int $productId;
    private string $productReference;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.url' => 'http://localhost']);
        $this->app['url']->forceRootUrl('http://localhost');
        $this->baseUrl = 'http://localhost';

        $user = User::where('email', self::EMAIL)->first();
        if (! $user || ! ($accountUser = $user->accountUsers()->first())) {
            $this->markTestSkipped('Reference user not available in this database.');
        }
        $this->accountId = (int) $accountUser->account_id;

        $warehouse = DB::table('warehouses')->where('account_id', $this->accountId)->whereNull('deleted_at')->value('id');
        $brandSource = DB::table('brand_source')->where('account_id', $this->accountId)->value('id');
        $city = DB::table('cities')->whereNull('deleted_at')->first();
        $product = DB::table('products as p')
            ->join('account_user as au', 'au.id', '=', 'p.account_user_id')
            ->where('au.account_id', $this->accountId)
            ->whereNull('p.deleted_at')
            ->select('p.id', 'p.reference')
            ->first();

        if (! $warehouse || ! $brandSource || ! $city || ! $product) {
            $this->markTestSkipped('Reference account needs warehouse, brand_source, city, and product.');
        }

        $this->warehouseId = (int) $warehouse;
        $this->brandSourceId = (int) $brandSource;
        $this->cityId = (int) $city->id;
        $this->productId = (int) $product->id;
        $this->productReference = (string) ($product->reference ?: '');

        Passport::actingAs($user, [], 'api');
    }

    private function csvUpload(string $filename, string $content): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'csv_test_');
        file_put_contents($path, $content);

        return new UploadedFile($path, $filename, 'text/csv', null, true);
    }

    public function test_csv_utf8_bom_and_semicolon_or_comma_auto_detection_with_shared_city_aliases(): void
    {
        // Register an account-specific Darija city alias
        CityAlias::create([
            'account_id' => $this->accountId,
            'city_id' => $this->cityId,
            'alias' => 'كازا تست',
            'normalized_alias' => 'كازا تست',
            'locale' => 'darija',
        ]);

        // Semicolon-delimited CSV with UTF-8 BOM
        $semicolonCsv = "\xEF\xBB\xBF"
            . "Nom;Téléphone;Adresse;Ville;Quantity;Prix\r\n"
            . "Amina Test;0612345678;Rue 1;كازا تست;2;250\r\n"
            . "Karim Test;0699887766;Rue 2;UnknownCityXYZ999;1;199\r\n";

        $res = $this->post('/api/order-imports', [
            'file' => $this->csvUpload('leads_semi.csv', $semicolonCsv),
            'defaults' => json_encode([
                'warehouse_id' => $this->warehouseId,
                'brand_source_id' => $this->brandSourceId,
            ]),
        ], ['Accept' => 'application/json']);

        $res->assertStatus(201)
            ->assertJsonPath('statut', 1)
            ->assertJsonPath('data.source', 'csv')
            ->assertJsonPath('data.totals.total', 2);

        $rows = $res->json('data.rows');
        $this->assertSame('Amina Test', $rows[0]['name']);
        $this->assertSame($this->cityId, (int) $rows[0]['city_id']);
        $this->assertSame(2, (int) $rows[0]['quantity']);
        $this->assertNull($rows[1]['city_id']);

        // Comma-delimited CSV
        $commaCsv = "Name,Phone,Address,City,Quantity,Price\n"
            . "Nadia Comma,0611112222,Ave 5,كازا تست,1,300\n";

        $res2 = $this->post('/api/order-imports', [
            'file' => $this->csvUpload('leads_comma.csv', $commaCsv),
        ], ['Accept' => 'application/json']);

        $res2->assertStatus(201)
            ->assertJsonPath('data.totals.total', 1)
            ->assertJsonPath('data.rows.0.name', 'Nadia Comma')
            ->assertJsonPath('data.rows.0.city_id', $this->cityId);
    }

    public function test_saved_templates_crud_and_apply_template(): void
    {
        // Create template
        $created = $this->postJson('/api/order-imports/templates', [
            'name' => 'Custom Sheet Format',
            'source' => 'csv',
            'mapping' => [
                'name' => 0,
                'phone' => 1,
                'city' => 2,
                'address' => 3,
                'price' => 4,
            ],
            'header_mapping' => [
                'name' => 'Col_Client',
                'phone' => 'Col_GSM',
                'city' => 'Col_Ville',
                'address' => 'Col_Adr',
                'price' => 'Col_Montant',
            ],
            'default_warehouse_id' => $this->warehouseId,
            'default_brand_source_id' => $this->brandSourceId,
            'default_carrier_price' => 35,
        ])->assertStatus(201)->json('data');

        $templateId = (int) $created['id'];

        // Duplicate name for same account is rejected
        $this->postJson('/api/order-imports/templates', [
            'name' => 'Custom Sheet Format',
            'mapping' => ['name' => 0],
        ])->assertStatus(422);

        // List templates
        $this->getJson('/api/order-imports/templates')
            ->assertOk()
            ->assertJsonFragment(['name' => 'Custom Sheet Format']);

        // Update template
        $this->putJson("/api/order-imports/templates/{$templateId}", [
            'name' => 'Renamed Sheet Format',
            'default_carrier_price' => 40,
        ])->assertOk()->assertJsonPath('data.name', 'Renamed Sheet Format');

        // Upload CSV with non-standard headers in a DIFFERENT column order (tests header-first matching)
        $csv = "Col_Montant;Col_Adr;Col_Client;Col_GSM;Col_Ville\n"
            . "450;Bd Anfa;Omar Header;0677889900;Casablanca\n";

        $uploaded = $this->post('/api/order-imports', [
            'file' => $this->csvUpload('custom_headers.csv', $csv),
        ], ['Accept' => 'application/json'])->assertStatus(201)->json('data');

        $batchId = (int) $uploaded['id'];

        // Apply saved template to the batch
        $applied = $this->postJson("/api/order-imports/{$batchId}/apply-template", [
            'template_id' => $templateId,
        ])->assertOk()->json('data');

        $this->assertSame('template', $applied['mapping_source']);
        $this->assertSame('Omar Header', $applied['rows'][0]['name']);
        $this->assertSame('0677889900', $applied['rows'][0]['phone']);
        $this->assertEquals(450.0, (float) $applied['rows'][0]['price']);
        $this->assertEquals(40.0, (float) $applied['rows'][0]['carrier_price']);

        // Delete template
        $this->deleteJson("/api/order-imports/templates/{$templateId}")
            ->assertOk()
            ->assertJsonPath('data.deleted', true);

        $this->assertDatabaseMissing('order_import_templates', ['id' => $templateId]);
    }

    public function test_status_filter_search_and_bulk_row_updates(): void
    {
        $csv = "Name;Phone;Address;City;Quantity;Price\n"
            . "Row One;0611000001;Addr 1;UnknownA;1;100\n"
            . "Row Two;0611000002;Addr 2;UnknownB;1;200\n"
            . "Row Three;0611000003;Addr 3;UnknownC;1;300\n";

        $batch = $this->post('/api/order-imports', [
            'file' => $this->csvUpload('bulk.csv', $csv),
        ], ['Accept' => 'application/json'])->assertStatus(201)->json('data');

        $batchId = (int) $batch['id'];
        $rowIds = collect($batch['rows'])->pluck('id')->all();

        // Mark row 3 as already created to verify bulkUpdateRows skips created rows
        OrderImportRow::whereKey($rowIds[2])->update(['status' => OrderImportRow::STATUS_CREATED]);

        // Status filter ?status=error returns only the 2 error rows
        $errorOnly = $this->getJson("/api/order-imports/{$batchId}?status=error")->assertOk();
        $this->assertCount(2, $errorOnly->json('data.rows'));

        // Status filter ?status=created returns only the 1 created row
        $createdOnly = $this->getJson("/api/order-imports/{$batchId}?status=created")->assertOk();
        $this->assertCount(1, $createdOnly->json('data.rows'));

        // Search filter
        $searchRes = $this->getJson("/api/order-imports/{$batchId}?search=Row+Two")->assertOk();
        $this->assertCount(1, $searchRes->json('data.rows'));
        $this->assertSame('Row Two', $searchRes->json('data.rows.0.name'));

        // Bulk update city_id, product_id, warehouse_id, brand_source_id on all 3 IDs (created row must stay untouched)
        $bulkRes = $this->postJson("/api/order-imports/{$batchId}/rows/bulk-update", [
            'row_ids' => $rowIds,
            'changes' => [
                'city_id' => $this->cityId,
                'product_id' => $this->productId,
                'warehouse_id' => $this->warehouseId,
                'brand_source_id' => $this->brandSourceId,
            ],
        ])->assertOk();

        $updatedRows = collect($bulkRes->json('data.rows'))->keyBy('id');
        $this->assertSame($this->cityId, (int) $updatedRows[$rowIds[0]]['city_id']);
        $this->assertSame($this->productId, (int) $updatedRows[$rowIds[0]]['product_id']);
        $this->assertSame($this->warehouseId, (int) $updatedRows[$rowIds[0]]['warehouse_id']);

        $this->assertSame($this->cityId, (int) $updatedRows[$rowIds[1]]['city_id']);
        $this->assertSame($this->productId, (int) $updatedRows[$rowIds[1]]['product_id']);

        // Created row was NOT modified
        $this->assertSame(OrderImportRow::STATUS_CREATED, $updatedRows[$rowIds[2]]['status']);
        $this->assertNull($updatedRows[$rowIds[2]]['city_id']);
    }

    public function test_inline_customer_trust_and_blacklist_payload_attached_to_rows(): void
    {
        $blacklistedPhone = '0655443322';

        $customer = Customer::create([
            'account_id' => $this->accountId,
            'name' => 'Blacklisted Buyer',
            'customer_type_id' => 1,
            'is_blacklisted' => true,
        ]);

        $phone = Phone::create([
            'title' => $blacklistedPhone,
            'account_id' => $this->accountId,
        ]);

        DB::table('phoneables')->insert([
            'phone_id' => $phone->id,
            'phoneable_id' => $customer->id,
            'phoneable_type' => Customer::class,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $csv = "Name;Phone;Address;City;Quantity;Price\n"
            . "Risky Lead;{$blacklistedPhone};Rue Risk;Casablanca;1;250\n"
            . "Fresh Lead;0600998877;Rue Clean;Casablanca;1;250\n";

        $res = $this->post('/api/order-imports', [
            'file' => $this->csvUpload('trust.csv', $csv),
        ], ['Accept' => 'application/json'])->assertStatus(201);

        $rows = $res->json('data.rows');
        $this->assertNotNull($rows[0]['customer_trust']);
        $this->assertSame($customer->id, (int) $rows[0]['customer_trust']['customer_id']);
        $this->assertTrue((bool) $rows[0]['customer_trust']['is_blacklisted']);

        $this->assertNull($rows[1]['customer_trust']);
    }
}
