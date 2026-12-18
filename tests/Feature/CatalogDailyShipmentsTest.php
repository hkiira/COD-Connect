<?php

namespace Tests\Feature;

use App\Services\CatalogOverviewService;
use App\Support\DateRangeNormalizer;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CatalogDailyShipmentsTest extends TestCase
{
    private string $originalConnection;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalConnection = DB::getDefaultConnection();
        config(['database.connections.catalog_daily_test' => ['driver' => 'sqlite', 'database' => ':memory:']]);
        DB::setDefaultConnection('catalog_daily_test');
        DB::unprepared(<<<'SQL'
            CREATE TABLE orders (id INTEGER, account_id INTEGER, pickup_id INTEGER, order_status_id INTEGER, created_at TEXT, deleted_at TEXT);
            CREATE TABLE pickups (id INTEGER, created_at TEXT, deleted_at TEXT);
            CREATE TABLE order_pva (id INTEGER, order_id INTEGER, product_variation_attribute_id INTEGER, quantity INTEGER, order_status_id INTEGER, deleted_at TEXT);
            CREATE TABLE products (id INTEGER, title TEXT, deleted_at TEXT);
            CREATE TABLE product_variation_attribute (id INTEGER, product_id INTEGER, variation_attribute_id INTEGER, deleted_at TEXT);
            CREATE TABLE variation_attributes (variation_attribute_id INTEGER, attribute_id INTEGER);
            CREATE TABLE attributes (id INTEGER, types_attribute_id INTEGER, title TEXT);
            CREATE TABLE type_attributes (id INTEGER, title TEXT);
            INSERT INTO products VALUES (1,'Alpha',NULL), (2,'Alpha',NULL), (3,'Beta','2026-01-18');
            INSERT INTO product_variation_attribute VALUES (11,1,101,NULL), (12,1,102,NULL), (21,2,NULL,NULL), (31,3,103,'2026-01-18');
            INSERT INTO type_attributes VALUES (1,'Couleur'), (2,'Taille');
            INSERT INTO attributes VALUES (1,1,'Noir'), (2,2,'42'), (3,2,'43');
            INSERT INTO variation_attributes VALUES (101,1), (101,2), (102,1), (102,3), (103,2);
            INSERT INTO pickups VALUES (1,'2026-01-15 10:00:00',NULL), (2,'2026-01-15 18:00:00',NULL),
                (3,'2026-01-15 23:30:00',NULL), (4,'2026-01-14 10:00:00',NULL), (5,'2026-01-15 12:00:00','2026-01-16');
            INSERT INTO orders VALUES (1,1,1,6,'2026-01-12',NULL), (2,1,2,11,'2026-01-12',NULL),
                (3,1,3,7,'2026-01-12',NULL), (4,2,1,6,'2026-01-12',NULL),
                (5,1,NULL,1,'2026-01-15',NULL), (6,1,4,6,'2026-01-15',NULL),
                (7,1,5,6,'2026-01-12',NULL), (8,1,1,6,'2026-01-12','2026-01-16');
            INSERT INTO order_pva VALUES (1,1,11,3,6,NULL), (2,1,12,7,6,NULL), (3,2,11,2,11,NULL),
                (4,3,11,4,7,NULL), (5,1,21,5,6,NULL), (6,1,31,1,6,NULL),
                (7,4,11,100,6,NULL), (8,5,11,100,1,NULL), (9,6,11,100,6,NULL),
                (10,7,11,100,6,NULL), (11,8,11,100,6,NULL),
                (12,1,11,100,2,NULL), (13,1,11,100,3,NULL), (14,1,11,100,6,'2026-01-16'),
                (15,1,11,0,6,NULL), (16,1,11,-10,6,NULL);
            SQL);
    }

    protected function tearDown(): void
    {
        DB::purge('catalog_daily_test');
        DB::setDefaultConnection($this->originalConnection);
        parent::tearDown();
    }

    private function shipments(string $start = '2026-01-15', string $end = '2026-01-17', int $account = 1): array
    {
        return app(CatalogOverviewService::class)->shipmentsByDay(DateRangeNormalizer::normalize($start, $end), $account);
    }

    public function test_daily_curves_sum_variations_without_attribute_fanout_and_match_all_details(): void
    {
        $data = $this->shipments();
        $this->assertSame(['2026-01-15', '2026-01-16', '2026-01-17'], $data['days']);
        $this->assertSame([
            ['id' => 1, 'name' => 'Alpha', 'quantities' => [12, 4, 0]],
            ['id' => 2, 'name' => 'Alpha', 'quantities' => [5, 0, 0]],
            ['id' => 3, 'name' => 'Beta', 'quantities' => [1, 0, 0]],
        ], $data['products']);
        $first = collect($data['details'])->first(fn ($row) => $row['date'] === '2026-01-15' && $row['variation_id'] === 11);
        $this->assertSame('Couleur: Noir · Taille: 42', $first['variation']);
        $this->assertSame(5, $first['quantity']);
        foreach ($data['products'] as $product) {
            foreach ($data['days'] as $index => $day) {
                $sum = collect($data['details'])->where('date', $day)->where('product_id', $product['id'])->sum('quantity');
                $this->assertSame($product['quantities'][$index], $sum);
            }
        }
        // Historical soft-deleted products/variations still describe their actual dispatches.
        $this->assertSame('Taille: 42', collect($data['details'])->firstWhere('product_id', 3)['variation']);
    }

    public function test_returns_do_not_reduce_dispatches_and_accounts_are_isolated(): void
    {
        $before = $this->shipments();
        DB::table('orders')->where('id', 1)->update(['order_status_id' => 11]);
        DB::table('order_pva')->whereIn('id', [1, 2])->update(['order_status_id' => 11]);
        $this->assertSame($before, $this->shipments());
        $this->assertSame([100, 0, 0], $this->shipments(account: 2)['products'][0]['quantities']);
    }

    public function test_pickup_date_and_business_midnight_determine_the_day_with_empty_days_preserved(): void
    {
        $data = $this->shipments('2026-01-16', '2026-01-17');
        $this->assertSame([4, 0], $data['products'][0]['quantities']);
        $this->assertSame('2026-01-16', $data['details'][0]['date']);
        $empty = $this->shipments('2026-01-17', '2026-01-17');
        $this->assertSame(['days' => ['2026-01-17'], 'products' => [], 'details' => []], $empty);
    }
}
