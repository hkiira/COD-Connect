<?php

namespace Tests\Feature;

use App\Models\Offer;
use App\Models\Product;
use App\Models\ProductVariationAttribute;
use App\Models\Supplier;
use App\Models\Warehouse;
use App\Support\AccountContext;
use App\Support\Products\ProductFilter;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ProductFilterQueryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.connections.filters' => ['driver' => 'sqlite', 'database' => ':memory:']]);
        DB::setDefaultConnection('filters');
        DB::unprepared(<<<'SQL'
            CREATE TABLE account_user (id INTEGER, account_id INTEGER);
            CREATE TABLE account_product (account_id INTEGER, product_id INTEGER);
            CREATE TABLE products (id INTEGER, account_user_id INTEGER, statut INTEGER, deleted_at TEXT);
            CREATE TABLE product_variation_attribute (id INTEGER, product_id INTEGER, variation_attribute_id INTEGER, statut INTEGER, deleted_at TEXT);
            CREATE TABLE variation_attributes (id INTEGER, variation_attribute_id INTEGER, attribute_id INTEGER, deleted_at TEXT);
            CREATE TABLE attributes (id INTEGER, types_attribute_id INTEGER, deleted_at TEXT);
            CREATE TABLE type_attributes (id INTEGER, deleted_at TEXT);
            CREATE TABLE warehouses (id INTEGER, account_id INTEGER, deleted_at TEXT);
            CREATE TABLE suppliers (id INTEGER, account_id INTEGER, deleted_at TEXT);
            CREATE TABLE warehouse_supplier (warehouse_id INTEGER, supplier_id INTEGER, statut INTEGER);
            CREATE TABLE warehouse_pva (warehouse_id INTEGER, product_variation_attribute_id INTEGER, statut INTEGER);
            CREATE TABLE supplier_pva (supplier_id INTEGER, product_variation_attribute_id INTEGER, statut INTEGER);
            CREATE TABLE offers (id INTEGER, account_id INTEGER, deleted_at TEXT);
            CREATE TABLE offerables (id INTEGER, offer_id INTEGER, offerable_type TEXT, offerable_id INTEGER);
            INSERT INTO account_user VALUES (7,1), (8,2);
            INSERT INTO products VALUES (1,7,1,NULL), (2,7,1,NULL), (3,8,1,NULL);
            INSERT INTO product_variation_attribute VALUES (11,1,11,1,NULL), (12,1,12,1,NULL), (13,1,13,1,NULL), (21,2,NULL,1,NULL), (31,3,NULL,1,NULL);
            INSERT INTO variation_attributes VALUES (11,NULL,NULL,NULL), (12,NULL,NULL,NULL), (13,NULL,NULL,NULL),
                (1,11,101,NULL), (2,11,201,NULL), (3,12,102,NULL), (4,12,202,NULL), (5,13,103,NULL), (6,13,201,NULL);
            INSERT INTO attributes VALUES (101,10,NULL), (102,10,NULL), (103,10,NULL), (201,20,NULL), (202,20,NULL);
            INSERT INTO type_attributes VALUES (10,NULL), (20,NULL);
            INSERT INTO warehouses VALUES (1,1,NULL), (2,1,NULL), (3,1,NULL), (4,2,NULL);
            INSERT INTO suppliers VALUES (1,1,NULL), (2,1,NULL), (3,1,NULL);
            INSERT INTO warehouse_supplier VALUES (1,1,1), (1,2,1), (2,1,1), (3,3,1), (4,1,1);
            INSERT INTO warehouse_pva VALUES (1,11,1), (2,12,1), (3,11,1), (4,11,1);
            INSERT INTO supplier_pva VALUES (1,11,1), (2,12,1), (3,11,1);
            INSERT INTO offers VALUES (1,1,NULL), (2,1,NULL), (3,1,NULL), (4,1,NULL);
            SQL);
    }

    private function product(int $size = 201): array
    {
        return ['product_id' => 1, 'groups' => [
            ['type_attribute_id' => 10, 'attribute_ids' => [101, 103]],
            ['type_attribute_id' => 20, 'attribute_ids' => [$size]],
        ]];
    }

    public function test_movement_ids_match_all_groups_on_one_variation_and_respect_account_scope(): void
    {
        AccountContext::run(1, function () {
            $this->assertSame([], ProductFilter::matchingVariationIds([$this->product(202)]));
            $filters = ProductFilter::normalize([$this->product(), ['product_id' => 2], ['product_id' => 3]]);
            $this->assertEqualsCanonicalizing([11, 13, 21], ProductFilter::matchingVariationIds($filters));
        });
    }

    public function test_relation_filters_intersect_with_products_including_legacy_ids(): void
    {
        AccountContext::run(1, function () {
            $warehouses = Warehouse::query();
            ProductFilter::applyListFilters($warehouses, [
                'product_filters' => [$this->product()], 'suppliers' => [1],
            ], ['suppliers' => 'suppliers']);
            $this->assertSame([1], $warehouses->pluck('id')->all());

            $suppliers = Supplier::query();
            ProductFilter::applyListFilters($suppliers, [
                'product_filters' => [$this->product()], 'warehouses' => [1],
            ], ['warehouses' => 'warehouses']);
            $this->assertSame([1], $suppliers->pluck('id')->all());

            $legacy = Supplier::query();
            ProductFilter::applyListFilters($legacy, [
                'products' => [1], 'warehouses' => [1],
            ], ['warehouses' => 'warehouses']);
            $this->assertEqualsCanonicalizing([1, 2], $legacy->pluck('id')->all());
        });
    }

    public function test_offers_require_both_the_warehouse_and_a_product_or_matching_variation(): void
    {
        AccountContext::run(1, function () {
            foreach ([[1, Product::class, 1], [2, ProductVariationAttribute::class, 11],
                [3, ProductVariationAttribute::class, 12], [4, Product::class, 1]] as [$id, $type, $target]) {
                DB::table('offerables')->insert([
                    ['offer_id' => $id, 'offerable_type' => $type, 'offerable_id' => $target],
                    ['offer_id' => $id, 'offerable_type' => Warehouse::class, 'offerable_id' => $id === 4 ? 2 : 1],
                ]);
            }
            $query = Offer::query();
            ProductFilter::applyListFilters($query, [
                'product_filters' => [$this->product()], 'warehouses' => [1],
            ], ['warehouses' => 'warehouses'], true);
            $this->assertEqualsCanonicalizing([1, 2], $query->pluck('id')->all());

            $unknown = Offer::query();
            ProductFilter::applyListFilters($unknown, [
                'product_filters' => [[
                    'product_id' => 1,
                    'groups' => [['type_attribute_id' => 10, 'attribute_ids' => [999]]],
                ]],
                'warehouses' => [1],
            ], ['warehouses' => 'warehouses'], true);
            $this->assertSame([], $unknown->pluck('id')->all());
        });
    }
}
