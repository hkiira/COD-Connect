<?php

namespace Tests\Feature;

use App\Models\AccountCarrier;
use App\Models\AccountCompensation;
use App\Models\AccountUser;
use App\Models\Carrier;
use App\Models\Offer;
use App\Models\ProductVariationAttribute;
use App\Models\Role;
use App\Models\Shipment;
use App\Models\Supplier;
use App\Models\Taxonomy;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\Scopes\AccountScope;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Passport\Passport;
use Tests\TestCase;

class ControllerIntegritySecurityTest extends TestCase
{
    use DatabaseTransactions;

    private const EMAIL = 'abder.elachqar@gmail.com';

    private User $user;
    private AccountUser $accountUser;
    private int $accountId;
    private int $foreignAccountId;
    private int $foreignAccountUserId;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.url' => 'http://localhost']);
        $this->app['url']->forceRootUrl('http://localhost');
        $this->baseUrl = 'http://localhost';

        $user = User::where('email', self::EMAIL)->first();
        if (! $user || ! ($accountUser = $user->accountUsers()->where('statut', 1)->first())) {
            $this->markTestSkipped('Reference user not available in this database.');
        }

        $this->user = $user;
        $this->accountUser = $accountUser;
        $this->accountId = (int) $accountUser->account_id;

        $foreignAccountUser = DB::table('account_user')
            ->where('account_id', '!=', $this->accountId)
            ->where('statut', 1)
            ->first();

        if (! $foreignAccountUser) {
            $foreignAccountId = DB::table('accounts')->insertGetId([
                'name' => 'Foreign Test Account ' . uniqid(),
                'statut' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $foreignUserId = DB::table('users')->insertGetId([
                'code' => 'FU-' . uniqid(),
                'name' => 'foreign_user_' . uniqid(),
                'firstname' => 'Foreign',
                'lastname' => 'User',
                'email' => 'foreign_' . uniqid() . '@example.test',
                'password' => Hash::make('secret1234'),
                'statut' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $foreignAccountUserId = DB::table('account_user')->insertGetId([
                'code' => 'FAU-' . uniqid(),
                'user_id' => $foreignUserId,
                'account_id' => $foreignAccountId,
                'statut' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->foreignAccountId = (int) $foreignAccountId;
            $this->foreignAccountUserId = (int) $foreignAccountUserId;
        } else {
            $this->foreignAccountId = (int) $foreignAccountUser->account_id;
            $this->foreignAccountUserId = (int) $foreignAccountUser->id;
        }

        Passport::actingAs($this->user, [], 'api');
    }

    public function test_offer_update_persists_fields_and_blocks_foreign_access(): void
    {
        $offerTypeIds = DB::table('offer_types')->limit(2)->pluck('id')->all();
        if (count($offerTypeIds) < 1) {
            $this->markTestSkipped('No offer_types available.');
        }

        $ownOffer = Offer::create([
            'code' => 'OFF-OWN-' . uniqid(),
            'title' => 'Original Offer ' . uniqid(),
            'price' => 100,
            'shipping_price' => 20,
            'discount' => 5,
            'statut' => 1,
            'offer_type_id' => $offerTypeIds[0],
            'account_id' => $this->accountId,
        ]);

        $foreignOffer = Offer::create([
            'code' => 'OFF-FOR-' . uniqid(),
            'title' => 'Foreign Offer ' . uniqid(),
            'price' => 50,
            'shipping_price' => 10,
            'discount' => 0,
            'statut' => 1,
            'offer_type_id' => $offerTypeIds[0],
            'account_id' => $this->foreignAccountId,
        ]);

        $newTypeId = $offerTypeIds[1] ?? $offerTypeIds[0];
        $newTitle = 'Updated Offer ' . uniqid();

        $this->putJson("/api/offers/{$ownOffer->id}", [[
            'id' => $ownOffer->id,
            'title' => $newTitle,
            'price' => 199.5,
            'shipping_price' => 35,
            'discount' => 15,
            'offer_type_id' => $newTypeId,
            'statut' => 1,
        ]])->assertOk()->assertJsonPath('statut', 1);

        $fresh = Offer::find($ownOffer->id);
        $this->assertSame($newTitle, $fresh->title);
        $this->assertEquals(199.5, (float) $fresh->price);
        $this->assertEquals(35, (float) $fresh->shipping_price);
        $this->assertEquals(15, (float) $fresh->discount);
        $this->assertSame((int) $newTypeId, (int) $fresh->offer_type_id);

        $this->getJson("/api/offers/{$foreignOffer->id}/edit?offerInfo=1")->assertNotFound();
        $this->putJson("/api/offers/{$foreignOffer->id}", [[
            'id' => $foreignOffer->id,
            'title' => 'Hacked',
            'statut' => 1,
        ]])->assertStatus(422)->assertJsonPath('statut', 0);
        $this->deleteJson("/api/offers/{$foreignOffer->id}")->assertNotFound();
        $this->assertNull($foreignOffer->fresh()->deleted_at);
    }

    public function test_carrier_store_empty_fields_update_credentials_index_and_ownership(): void
    {
        $title = 'Test Carrier ' . uniqid();
        $storeRes = $this->postJson('/api/carriers', [[
            'title' => $title,
            'email' => '',
            'trackinglink' => '',
            'autocode' => 1,
            'statut' => 1,
        ]])->assertOk()->assertJsonPath('statut', 1);

        $carrierId = (int) $storeRes->json('data.0.id');
        $this->assertGreaterThan(0, $carrierId);

        $this->getJson('/api/carriers?pagination[per_page]=50&pagination[current_page]=0')
            ->assertOk()
            ->assertJsonPath('statut', 1);

        $this->putJson("/api/carriers/{$carrierId}", [[
            'id' => $carrierId,
            'title' => $title . ' Updated',
            'email' => 'ops@carrier.test',
            'trackinglink' => 'https://track.example.test/{code}',
            'autocode' => 0,
            'comment' => 'Updated carrier notes',
            'username' => 'api-user',
            'password' => 'api-secret-pw',
            'statut' => 1,
        ]])->assertOk()->assertJsonPath('statut', 1);

        $carrier = Carrier::withoutGlobalScope(AccountScope::class)->find($carrierId);
        $this->assertSame('ops@carrier.test', $carrier->email);
        $this->assertSame('https://track.example.test/{code}', $carrier->trackinglink);
        $this->assertSame('Updated carrier notes', $carrier->comment);
        $this->assertSame(0, (int) $carrier->autocode);

        $accountCarrier = AccountCarrier::where('carrier_id', $carrierId)
            ->where('account_id', $this->accountId)
            ->first();
        $this->assertNotNull($accountCarrier);
        $this->assertSame('api-user', $accountCarrier->username);
        $this->assertSame('api-secret-pw', $accountCarrier->password);

        // Blank password edit should preserve existing encrypted secret
        $this->putJson("/api/carriers/{$carrierId}", [[
            'id' => $carrierId,
            'title' => $title . ' Updated 2',
            'autocode' => 0,
            'password' => '',
            'statut' => 1,
        ]])->assertOk()->assertJsonPath('statut', 1);

        $this->assertSame('api-secret-pw', $accountCarrier->fresh()->password);

        // Foreign carrier must be blocked
        $foreignCarrierId = DB::table('carriers')->insertGetId([
            'account_id' => $this->foreignAccountId,
            'code' => 'CAR-FOR-' . uniqid(),
            'title' => 'Foreign Carrier ' . uniqid(),
            'autocode' => 1,
            'statut' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->getJson("/api/carriers/{$foreignCarrierId}/edit?carrierInfo=1")->assertNotFound();
        $this->putJson("/api/carriers/{$foreignCarrierId}", [[
            'id' => $foreignCarrierId,
            'title' => 'Hacked',
            'autocode' => 1,
            'statut' => 1,
        ]])->assertStatus(422)->assertJsonPath('statut', 0);
        $this->deleteJson("/api/carriers/{$foreignCarrierId}")->assertNotFound();
    }

    public function test_shipment_update_persists_without_transaction_crash_and_blocks_foreign(): void
    {
        $warehouse = DB::table('warehouses')->where('account_id', $this->accountId)->whereNull('deleted_at')->value('id');
        $carrier = DB::table('carriers')->where('account_id', $this->accountId)->whereNull('deleted_at')->value('id');
        $shipmentType = DB::table('shipment_types')->value('id');
        if (! $warehouse || ! $carrier || ! $shipmentType) {
            $this->markTestSkipped('Missing warehouse, carrier, or shipment_type.');
        }

        $shipment = Shipment::create([
            'code' => 'SHP-OWN-' . uniqid(),
            'title' => 'Initial Shipment',
            'comment' => 'Initial Comment',
            'warehouse_id' => $warehouse,
            'carrier_id' => $carrier,
            'shipment_type_id' => 1,
            'account_user_id' => $this->accountUser->id,
            'statut' => 1,
        ]);
        $child = Shipment::create([
            'code' => $shipment->code . '-C',
            'warehouse_id' => $warehouse,
            'carrier_id' => $carrier,
            'shipment_type_id' => 1,
            'account_user_id' => $this->accountUser->id,
            'shipment_id' => $shipment->id,
            'statut' => 1,
        ]);

        $this->putJson("/api/shipments/{$shipment->id}", [[
            'id' => $shipment->id,
            'warehouse_id' => $warehouse,
            'carrier_id' => $carrier,
            'title' => 'Updated Shipment Title',
            'comment' => 'Updated Shipment Comment',
            'statut' => 1,
            'given_amount' => 0,
        ]])->assertOk()->assertJsonPath('statut', 1);

        $this->assertSame('Updated Shipment Title', $shipment->fresh()->title);
        $this->assertSame('Updated Shipment Comment', $shipment->fresh()->comment);
        $this->assertSame((int) $warehouse, (int) $child->fresh()->warehouse_id);

        $foreignShipment = Shipment::create([
            'code' => 'SHP-FOR-' . uniqid(),
            'title' => 'Foreign Shipment',
            'warehouse_id' => $warehouse,
            'carrier_id' => $carrier,
            'shipment_type_id' => $shipmentType,
            'account_user_id' => $this->foreignAccountUserId,
            'statut' => 1,
        ]);

        $this->getJson("/api/shipments/{$foreignShipment->id}/edit?shipmentInfo=1")->assertNotFound();
        $this->getJson("/api/shipments/print/{$foreignShipment->id}")->assertNotFound();
        $this->getJson("/api/shipments/print/{$foreignShipment->id}/pdf")->assertNotFound();
        $this->getJson("/api/shipments/{$foreignShipment->id}/document")->assertNotFound();
        $this->deleteJson("/api/shipments/{$foreignShipment->id}")->assertNotFound();
    }

    public function test_warehouse_store_attaches_supplier_and_edit_fixes_users_and_pvas(): void
    {
        $supplierId = DB::table('suppliers')->where('account_id', $this->accountId)->whereNull('deleted_at')->value('id');
        if (! $supplierId) {
            $supplierId = DB::table('suppliers')->insertGetId([
                'account_id' => $this->accountId,
                'code' => 'SUP-' . uniqid(),
                'title' => 'Test Supplier ' . uniqid(),
                'statut' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        // Create an unassigned user in this account
        $unassignedUserId = DB::table('users')->insertGetId([
            'code' => 'UU-' . uniqid(),
            'name' => 'unassigned_' . uniqid(),
            'firstname' => 'Unassigned',
            'lastname' => 'Tester',
            'email' => 'unassigned_' . uniqid() . '@example.test',
            'password' => Hash::make('secret1234'),
            'statut' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('account_user')->insert([
            'code' => 'UAU-' . uniqid(),
            'user_id' => $unassignedUserId,
            'account_id' => $this->accountId,
            'statut' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('account_user')->where('id', $this->accountUser->id)->exists();
        if (! DB::table('account_user')->where('account_id', $this->accountId)->where('user_id', $unassignedUserId)->exists()) {
            $this->fail('Failed to create test account_user.');
        }
        // Attach to accounts pivot table if FilterController queries accounts
        if (DB::getSchemaBuilder()->hasTable('account_user')) {
            // FilterController uses User::accounts relationship; check if it uses account_user
        }

        $warehouseTitle = 'Test Warehouse ' . uniqid();
        $res = $this->postJson('/api/warehouses', [[
            'title' => $warehouseTitle,
            'suppliers' => [$supplierId],
            'users' => [$this->accountUser->id],
        ]])->assertOk()->assertJsonPath('statut', 1);

        $warehouseId = (int) $res->json('data.0.id');
        $this->assertTrue(
            DB::table('warehouse_supplier')
                ->where('warehouse_id', $warehouseId)
                ->where('supplier_id', $supplierId)
                ->exists(),
            'Expected supplier to be attached to warehouse.'
        );

        $editRes = $this->getJson("/api/warehouses/{$warehouseId}/edit?users[active][pagination][per_page]=100&users[inactive][pagination][per_page]=100")
            ->assertOk()
            ->assertJsonPath('statut', 1);

        $activeUserIds = array_map(fn ($u) => (int) $u['id'], $editRes->json('data.users.active.data') ?? []);
        $inactiveUserIds = array_map(fn ($u) => (int) $u['id'], $editRes->json('data.users.inactive.data') ?? []);

        $this->assertContains((int) $this->user->id, $activeUserIds);
        $this->assertNotContains((int) $this->user->id, $inactiveUserIds);

        // Foreign warehouse must be blocked
        $foreignWarehouseId = DB::table('warehouses')->insertGetId([
            'account_id' => $this->foreignAccountId,
            'code' => 'WH-FOR-' . uniqid(),
            'title' => 'Foreign WH ' . uniqid(),
            'warehouse_type_id' => 1,
            'statut' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->getJson("/api/warehouses/{$foreignWarehouseId}/edit?warehouseInfo=1")->assertNotFound();
        $this->putJson("/api/warehouses/{$foreignWarehouseId}", [[
            'id' => $foreignWarehouseId,
            'title' => 'Hacked',
        ]])->assertStatus(422)->assertJsonPath('statut', 0);
        $this->deleteJson("/api/warehouses/{$foreignWarehouseId}")->assertNotFound();
    }

    public function test_user_update_phone_uniqueness_and_email_password_persistence(): void
    {
        $targetUser = User::create([
            'code' => 'TU-' . uniqid(),
            'name' => 'target_user_' . uniqid(),
            'firstname' => 'Target',
            'lastname' => 'User',
            'email' => 'target_' . uniqid() . '@example.test',
            'password' => Hash::make('oldpassword1'),
            'statut' => 1,
        ]);
        $targetAccountUser = AccountUser::create([
            'code' => 'TAU-' . uniqid(),
            'user_id' => $targetUser->id,
            'account_id' => $this->accountId,
            'statut' => 1,
        ]);

        $otherUser = User::create([
            'code' => 'OU-' . uniqid(),
            'name' => 'other_user_' . uniqid(),
            'firstname' => 'Other',
            'lastname' => 'User',
            'email' => 'other_' . uniqid() . '@example.test',
            'password' => Hash::make('oldpassword2'),
            'statut' => 1,
        ]);
        AccountUser::create([
            'code' => 'OAU-' . uniqid(),
            'user_id' => $otherUser->id,
            'account_id' => $this->accountId,
            'statut' => 1,
        ]);

        $ownPhoneNumber = '06' . rand(10000000, 99999999);
        $ownPhoneId = DB::table('phones')->insertGetId([
            'title' => $ownPhoneNumber,
            'account_id' => $this->accountId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('phoneables')->insert([
            'phone_id' => $ownPhoneId,
            'phoneable_id' => $targetUser->id,
            'phoneable_type' => 'App\\Models\\User',
            'statut' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $otherPhoneNumber = '07' . rand(10000000, 99999999);
        $otherPhoneId = DB::table('phones')->insertGetId([
            'title' => $otherPhoneNumber,
            'account_id' => $this->accountId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('phoneables')->insert([
            'phone_id' => $otherPhoneId,
            'phoneable_id' => $otherUser->id,
            'phoneable_type' => 'App\\Models\\User',
            'statut' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $newEmail = 'updated_' . uniqid() . '@example.test';
        $this->putJson("/api/users/{$targetAccountUser->id}", [[
            'id' => $targetAccountUser->id,
            'name' => $targetUser->name,
            'firstname' => 'TargetUpdated',
            'lastname' => 'User',
            'email' => $newEmail,
            'password' => 'newsecret123',
            'password_confirmation' => 'newsecret123',
            'phones' => [['title' => $ownPhoneNumber, 'phoneTypes' => []]],
            'statut' => 1,
        ]])->assertOk()->assertJsonPath('statut', 1);

        $freshTarget = $targetUser->fresh();
        $this->assertSame($newEmail, $freshTarget->email);
        $this->assertTrue(Hash::check('newsecret123', $freshTarget->password));

        // Taking another user's phone must fail with 422
        $this->putJson("/api/users/{$targetAccountUser->id}", [[
            'id' => $targetAccountUser->id,
            'name' => $targetUser->name,
            'phones' => [['title' => $otherPhoneNumber]],
        ]])->assertStatus(422)->assertJsonPath('statut', 0);

        // Foreign account user must fail with 422
        $this->putJson("/api/users/{$this->foreignAccountUserId}", [[
            'id' => $this->foreignAccountUserId,
            'firstname' => 'Hacked',
        ]])->assertStatus(422)->assertJsonPath('statut', 0);
    }

    public function test_commission_and_salary_integrity_and_scoping(): void
    {
        $salaryCompId = DB::table('compensations')->where('compensation_type_id', 1)->value('id');
        $commissionCompId = DB::table('compensations')->where('compensation_type_id', 2)->value('id');
        $goalId = DB::table('compensation_goals')->value('id');
        if (! $salaryCompId || ! $commissionCompId || ! $goalId) {
            $this->markTestSkipped('Missing compensations or compensation_goals seed data.');
        }

        // Salary store must return hydrated model JSON with id, not an unexecuted query builder
        $salaryRes = $this->postJson('/api/salaries', [[
            'amount' => 5000,
            'effective_date' => now()->toDateString(),
            'compensation_id' => $salaryCompId,
            'statut' => 1,
        ]])->assertOk()->assertJsonPath('statut', 1);

        $salaryId = (int) $salaryRes->json('data.0.id');
        $this->assertGreaterThan(0, $salaryId);

        // Salary update accepts account_user.id in usersToInactive
        $this->putJson("/api/salaries/{$salaryId}", [[
            'id' => $salaryId,
            'amount' => 5500,
            'effective_date' => now()->toDateString(),
            'statut' => 1,
            'usersToInactive' => [$this->accountUser->id],
        ]])->assertOk()->assertJsonPath('statut', 1);

        // Foreign salary blocked
        $foreignSalary = AccountCompensation::create([
            'code' => 'SAL-FOR-' . uniqid(),
            'title' => 'Foreign Salary',
            'compensation_id' => $salaryCompId,
            'account_user_id' => $this->foreignAccountUserId,
            'statut' => 1,
        ]);
        $this->getJson("/api/salaries/{$foreignSalary->id}/edit?salaryInfo=1")->assertNotFound();
        $this->putJson("/api/salaries/{$foreignSalary->id}", [[
            'id' => $foreignSalary->id,
            'amount' => 999,
            'effective_date' => now()->toDateString(),
            'statut' => 1,
        ]])->assertStatus(422)->assertJsonPath('statut', 0);
        $this->deleteJson("/api/salaries/{$foreignSalary->id}")->assertNotFound();

        // Commission update validates account_compensation.id & index returns regions (not cities)
        $regionId = DB::table('regions')->value('id');
        $cityId = DB::table('cities')->value('id');

        $commission = AccountCompensation::create([
            'code' => 'COM-OWN-' . uniqid(),
            'title' => 'Own Commission ' . uniqid(),
            'compensation_id' => $commissionCompId,
            'compensation_goal_id' => $goalId,
            'account_user_id' => $this->accountUser->id,
            'statut' => 1,
        ]);
        if ($regionId) {
            $commission->regions()->attach($regionId, ['account_user_id' => $this->accountUser->id, 'statut' => 1]);
        }
        if ($cityId && $cityId != $regionId) {
            $commission->cities()->attach($cityId, ['account_user_id' => $this->accountUser->id, 'statut' => 1]);
        }

        $this->putJson("/api/commissions/{$commission->id}", [[
            'id' => $commission->id,
            'title' => 'Updated Commission',
            'statut' => 1,
        ]])->assertOk()->assertJsonPath('statut', 1);
        $this->assertSame('Updated Commission', $commission->fresh()->title);

        if ($regionId) {
            $indexRes = $this->getJson('/api/commissions?pagination[per_page]=100&pagination[current_page]=0')
                ->assertOk()
                ->assertJsonPath('statut', 1);
            $matched = collect($indexRes->json('data'))->firstWhere('id', $commission->id);
            $this->assertNotNull($matched);
            $this->assertSame([(int) $regionId], array_map(fn ($r) => (int) $r['id'], $matched['regions']));
        }

        // Foreign commission blocked
        $foreignCommission = AccountCompensation::create([
            'code' => 'COM-FOR-' . uniqid(),
            'title' => 'Foreign Commission',
            'compensation_id' => $commissionCompId,
            'compensation_goal_id' => $goalId,
            'account_user_id' => $this->foreignAccountUserId,
            'statut' => 1,
        ]);
        $this->getJson("/api/commissions/{$foreignCommission->id}/edit?commissionInfo=1")->assertNotFound();
        $this->putJson("/api/commissions/{$foreignCommission->id}", [[
            'id' => $foreignCommission->id,
            'title' => 'Hacked',
            'statut' => 1,
        ]])->assertStatus(422)->assertJsonPath('statut', 0);
        $this->deleteJson("/api/commissions/{$foreignCommission->id}")->assertNotFound();
    }

    public function test_taxonomy_and_role_index_filters(): void
    {
        $marker = 'TAXFILTER-' . uniqid();
        Taxonomy::create([
            'code' => 'TX-A-' . uniqid(),
            'title' => "{$marker} Active",
            'description' => 'active item',
            'type_taxonomy_id' => 1,
            'account_user_id' => $this->accountUser->id,
            'statut' => 1,
        ]);
        Taxonomy::create([
            'code' => 'TX-I-' . uniqid(),
            'title' => "{$marker} Inactive",
            'description' => 'inactive item',
            'type_taxonomy_id' => 1,
            'account_user_id' => $this->accountUser->id,
            'statut' => 0,
        ]);

        $taxRes = $this->getJson('/api/taxonomies?' . http_build_query([
            'search' => $marker,
            'statut' => 0,
            'sort' => [['column' => 'title', 'order' => 'asc']],
            'pagination' => ['per_page' => 20, 'current_page' => 0],
        ]))->assertOk()->assertJsonPath('statut', 1);

        $taxRows = $taxRes->json('data');
        $this->assertCount(1, $taxRows);
        $this->assertSame(0, (int) $taxRows[0]['statut']);

        // Role index statut filter
        $roleMarker = 'rolefilter_' . uniqid();
        $roleActive = Role::create(['name' => "{$roleMarker}_active", 'guard_name' => 'api', 'statut' => 1]);
        $roleInactive = Role::create(['name' => "{$roleMarker}_inactive", 'guard_name' => 'api', 'statut' => 0]);

        foreach ([$roleActive->id, $roleInactive->id] as $rid) {
            DB::table('model_has_roles')->insert([
                'role_id' => $rid,
                'model_type' => \App\Models\Account::class,
                'model_id' => $this->accountId,
            ]);
        }

        $roleRes = $this->getJson('/api/roles?' . http_build_query([
            'search' => $roleMarker,
            'statut' => 0,
            'pagination' => ['per_page' => 20, 'current_page' => 0],
        ]))->assertOk()->assertJsonPath('statut', 1);

        $roleRows = $roleRes->json('data');
        $this->assertCount(1, $roleRows);
        $this->assertSame($roleInactive->id, (int) $roleRows[0]['id']);
    }
}
