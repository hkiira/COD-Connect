<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use Tests\TestCase;

class OrderEditPerformanceTest extends TestCase
{
    use DatabaseTransactions;

    private const EMAIL = 'abder.elachqar@gmail.com';
    // Includes auth/RBAC middleware queries executed before OrderController::edit()
    // plus all eager-loaded Order/Product/Comment queries.
    private const MAX_QUERIES = 110;

    private int $accountId;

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
        Passport::actingAs($user, [], 'api');
    }

    private function fetchEdit(int $orderId): array
    {
        $url = "/api/orders/{$orderId}/edit?orderInfo=1&products[active][search]=&comments[active][search]=&comments[active][pagination][per_page]=10&comments[active][pagination][current_page]=0";

        DB::flushQueryLog();
        DB::enableQueryLog();
        $response = $this->getJson($url);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        return [$response, $queries];
    }

    public function test_order_edit_eager_loads_and_avoids_n_plus_one(): void
    {
        $smallOrderId = DB::table('orders')
            ->select('orders.id')
            ->where('orders.account_id', $this->accountId)
            ->whereNull('orders.deleted_at')
            ->whereRaw('(SELECT COUNT(*) FROM order_pva WHERE order_pva.order_id = orders.id AND order_pva.deleted_at IS NULL AND order_pva.quantity > 0) = 1')
            ->whereRaw('(SELECT COUNT(*) FROM order_comment WHERE order_comment.order_id = orders.id AND order_comment.deleted_at IS NULL) BETWEEN 1 AND 2')
            ->value('id');

        $largeOrderId = DB::table('orders')
            ->select('orders.id')
            ->where('orders.account_id', $this->accountId)
            ->whereNull('orders.deleted_at')
            ->whereRaw('(SELECT COUNT(*) FROM order_pva WHERE order_pva.order_id = orders.id AND order_pva.deleted_at IS NULL AND order_pva.quantity > 0) >= 3')
            ->whereRaw('(SELECT COUNT(*) FROM order_comment WHERE order_comment.order_id = orders.id AND order_comment.deleted_at IS NULL) >= 5')
            ->value('id');

        if (! $smallOrderId || ! $largeOrderId) {
            $this->markTestSkipped('Account lacks both a small and multi-line/comment order.');
        }

        [$smallResp, $smallQueries] = $this->fetchEdit((int) $smallOrderId);
        [$largeResp, $largeQueries] = $this->fetchEdit((int) $largeOrderId);

        $smallResp->assertOk()->assertJsonPath('statut', 1);
        $largeResp->assertOk()->assertJsonPath('statut', 1);

        $largeResp->assertJsonStructure([
            'statut',
            'data' => [
                'orderInfo' => ['id', 'code', 'customer', 'order_status', 'reviews', 'review_score'],
                'products' => ['active' => ['data']],
                'comments' => ['active' => ['data']],
            ],
        ]);

        $smallCount = count($smallQueries);
        $largeCount = count($largeQueries);

        $this->assertLessThanOrEqual(self::MAX_QUERIES, $smallCount, "Small order used {$smallCount} queries");
        $this->assertLessThanOrEqual(self::MAX_QUERIES, $largeCount, "Large order used {$largeCount} queries");
        $this->assertLessThanOrEqual(
            5,
            $largeCount - $smallCount,
            "Query count grew with lines/comments: small={$smallCount}, large={$largeCount}"
        );
    }

    public function test_order_edit_does_not_issue_redundant_unscoped_order_find(): void
    {
        $orderId = DB::table('orders')
            ->where('account_id', $this->accountId)
            ->whereNull('deleted_at')
            ->value('id');

        if (! $orderId) {
            $this->markTestSkipped('No order available.');
        }

        [$response, $queries] = $this->fetchEdit((int) $orderId);
        $response->assertOk()->assertJsonPath('statut', 1);

        $orderSelects = array_filter($queries, function (array $q) {
            $sql = strtolower($q['query']);
            return str_contains($sql, 'from `orders`') && str_contains($sql, 'where `orders`.`id` = ?');
        });

        $this->assertLessThanOrEqual(
            2,
            count($orderSelects),
            'Expected only the scoped find() (plus attempts selectRaw), found: ' . count($orderSelects)
        );
    }
}
