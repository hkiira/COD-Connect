<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\AfraShippingController;
use App\Http\Controllers\OrderWorkspaceController;

use App\Http\Controllers\Api\ReviewController;
use App\Http\Controllers\Api\ReviewQuestionController;
use App\Http\Controllers\{
    CatalogToolsController,
    RoleController,
    OrderStatusController,
    UserController,
    PhoneController,
    RegionController,
    CountryController,
    CityController,
    AccountController,
    AccountMergeController,
    AccountCleanupController,
    AttributeController,
    CategoryController,
    ProductController,
    PhoneTypesController,
    AddressController,
    CarrierController,
    SupplierController,
    PaymentTypeController,
    PaymentMethodController,
    ChargeTypeController,
    ChargeController,
    AccountCarrierCity,
    TypeAttributeController,
    BrandController,
    SourceController,
    DeliveryMenController,
    SupplierOrderController,
    SupplierReceiptController,
    OfferController,
    VariationAttributesController,
    CustomerController,
    CommentController,
    SubCommentController,
    OrderController,
    OrderImportController,
    OrderDuplicateController,
    PermissionController,
    ImageController,
    FilterController,
    SectorController,
    WarehouseNatureController,
    WarehouseTypeController,
    WarehouseController,
    PartitionController,
    RayController,
    TaxonomyController,
    TypeTaxonomyController,
    DefaultCodeController,
    RestoreController,
    OfferTypeController,
    MeasurementController,
    PVAPackController,
    MouvementTypeController,
    DeplacementController,
    ChargementController,
    TransfertController,
    CycleCountController,
    ReturnController,
    CustomerTypeController,
    CommissionTypeController,
    CommissionController,
    AccountCarrierController,
    ImageTypeController,
    RoleTypeController,
    PermissionTypeController,
    PickupController,
    TransactionController,
    ShipmentController,
    ShipmentTypeController,
    TransactionTypeController,
    ProductTypeController,
    PdfController,
    ExitslipController,
    InventoryController,
    ReceiptController,
    ImportController,
    PaymentController,
    SalaryController,
    BonusController,
    CompensationableController,
    ExpenseTypeController,
    ExpenseController,
    DashboardController,
    OldApiController,
    OldSysController,
    PVAController,
    AfraDeliveryController,
    StockController,
    OverviewController,
    OrderSyncSettingsController,
    MouvementController,
    AnalyticsController,
    WooCommerceWebhookController,
    NextController,
    ProductAnalyticsController
};
use App\Http\Controllers\AccessControlController;
use App\Http\Controllers\API\RegisterController;
use App\Models\ExpenseType;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| is assigned the "api" middleware group. Enjoy building your API!
|
*/

// Route::middleware('auth:sanctum')->get('/user', function (Request $request) {
//     return $request->user();
// });
Route::post('register_new_account', [RegisterController::class, 'register_new_account']);
Route::post('login', [RegisterController::class, 'login'])->middleware('throttle:login')->name('login');
Route::post('auth/activate', [AccessControlController::class, 'activate'])->middleware('throttle:login');
Route::get('filterselect/wp-cities', [FilterController::class, 'cities']);
Route::post('wc/stores/discover', [WooCommerceWebhookController::class, 'discover']);
Route::post('wc/stores/{id}/webhook', [WooCommerceWebhookController::class, 'handle']);
// Route::resource('PhoneTypes', PhoneTypesController::class);

Route::middleware(['VerifyDomain', 'auth:api', 'access'])->group(function () {
    Route::get('inventory', [StockController::class, 'index']);
});

Route::middleware(['auth:api', 'VerifyDomain', 'access'])->group(function () {
    Route::get('auth/me', [AccessControlController::class, 'me']);
    Route::get('returns/print/{id}', [ReturnController::class, 'generatePdf']);
    Route::get('returns/inventory/{id}', [ReturnController::class, 'inventoryPdf']);
    Route::get('receipts/print/{id}', [ReceiptController::class, 'generatePdf']);
    Route::get('receipts/inventory/{id}', [ReceiptController::class, 'inventoryPdf']);
    Route::get('exitslips/print/{id}', [ExitslipController::class, 'generatePdf']);
    Route::get('exitslips/inventory/{id}', [ExitslipController::class, 'inventoryPdf']);
    Route::get('deplacements/print/{id}', [DeplacementController::class, 'generatePdf']);
    Route::get('deplacements/inventory/{id}', [DeplacementController::class, 'inventoryPdf']);
    Route::get('supplier_receipts/print/{id}', [SupplierReceiptController::class, 'generatePdf']);
    Route::get('supplier_orders/print/{id}', [SupplierOrderController::class, 'generatePdf']);
    Route::post('orders/{inTransitOrderId}/swap-delivery/{newOrderId}', [OrderController::class, 'swapDelivery']);
// the parcels of the same city and products this order can take over
Route::get('orders/{id}/swap-candidates', [OrderController::class, 'swapCandidates']);
    Route::get('orders/print/{id}', [OrderController::class, 'generatePdf']);
    Route::get('pickups/tickets/{id}', [PickupController::class, 'generateTickets']);
    Route::get('pickups/print/{id}', [PickupController::class, 'generatePdf']);

    Route::get('expenses/export', [ExpenseController::class, 'export']);
    Route::get('expenses/{id}/receipt', [ExpenseController::class, 'downloadReceipt']);
    Route::post('expenses/{id}/receipt', [ExpenseController::class, 'uploadReceipt']);
    Route::resource('expenses', ExpenseController::class);
    Route::resource('expense_types', ExpenseTypeController::class);
    Route::resource('exitslips', ExitslipController::class);
    Route::resource('countries', CountryController::class);
    Route::resource('inventories', InventoryController::class);
    Route::resource('regions', RegionController::class);
    Route::get('city-aliases', [\App\Http\Controllers\CityAliasController::class, 'index']);
    Route::post('city-aliases', [\App\Http\Controllers\CityAliasController::class, 'store']);
    Route::put('city-aliases/{id}', [\App\Http\Controllers\CityAliasController::class, 'update']);
    Route::delete('city-aliases/{id}', [\App\Http\Controllers\CityAliasController::class, 'destroy']);
    Route::resource('cities', CityController::class);
    Route::resource('sectors', SectorController::class);
    Route::resource('permissions', PermissionController::class);
    Route::resource('roles', RoleController::class);
    Route::resource('sources', SourceController::class);
    Route::resource('brands', BrandController::class);
    Route::resource('images', ImageController::class);
    Route::resource('warehouse_types', WarehouseTypeController::class);
    Route::resource('warehouse_natures', WarehouseNatureController::class);
    Route::resource('type_attributes', TypeAttributeController::class);
    Route::resource('type_taxonomies', TypeTaxonomyController::class);
    Route::resource('taxonomies', TaxonomyController::class);
    Route::resource('attributes', AttributeController::class);
    Route::resource('categories', CategoryController::class);
    Route::resource('type_phones', PhoneTypesController::class);
    Route::resource('suppliers', SupplierController::class);
    Route::resource('phones', PhoneController::class);
    Route::resource('addresses', AddressController::class);
    Route::resource('warehouses', WarehouseController::class);
    Route::resource('partitions', PartitionController::class);
    Route::resource('rays', RayController::class);
    Route::get('offers/eligible', [OfferController::class, 'eligible']);
    Route::get('offers/create', [OfferController::class, 'createData']);
    Route::resource('offers', OfferController::class)->except(['create']);
    Route::post('products/{id}/variation-images', [ProductController::class, 'updateVariationImages']);
    Route::get('products/{id}/movements', [ProductAnalyticsController::class, 'movements']);
    Route::get('products/{id}/performance', [ProductAnalyticsController::class, 'performance']);
    Route::resource('products', ProductController::class);
    Route::resource('variation_attributes', VariationAttributesController::class);
    Route::resource('pvas', PVAController::class);
    Route::resource('users', UserController::class);
    Route::get('access-control', [AccessControlController::class, 'index']);
    Route::post('access-control/users', [AccessControlController::class, 'storeUser']);
    Route::put('access-control/users/{accountUserId}', [AccessControlController::class, 'updateUser']);
    Route::post('access-control/roles', [AccessControlController::class, 'storeRole']);
    Route::put('access-control/roles/{roleId}', [AccessControlController::class, 'updateRole']);
    Route::post('access-control/roles/{roleId}/customize', [AccessControlController::class, 'customizeRole']);
    Route::post('access-control/permissions', [AccessControlController::class, 'storePermission']);
    Route::post('access-control/sync-defaults', [AccessControlController::class, 'syncDefaults']);
    Route::post('access-control/users/{accountUserId}/overrides', [AccessControlController::class, 'storeOverride']);
    Route::delete('access-control/users/{accountUserId}/overrides/{permissionId}', [AccessControlController::class, 'deleteOverride']);
    Route::put('access-control/users/{accountUserId}/scope', [AccessControlController::class, 'updateScope']);
    Route::post('access-control/users/{accountUserId}/activation', [AccessControlController::class, 'issueActivation']);
    Route::get('access-control/audit/export', [AccessControlController::class, 'auditExport']);
    Route::get('access-control/audit', [AccessControlController::class, 'auditIndex']);
    Route::get('access-control/health', [AccessControlController::class, 'securityHealth']);
    Route::resource('accounts', AccountController::class);
    Route::get('account-merge/accounts', [AccountMergeController::class, 'accounts']);
    Route::get('account-merge/inspect', [AccountMergeController::class, 'inspect']);
    Route::post('account-merge/draft', [AccountMergeController::class, 'saveDraft']);
    Route::post('account-merge/preview', [AccountMergeController::class, 'preview']);
    Route::post('account-merge/execute', [AccountMergeController::class, 'execute']);
    Route::get('account-cleanup/accounts', [AccountCleanupController::class, 'index']);
    Route::get('account-cleanup/inspect/{id}', [AccountCleanupController::class, 'inspect']);
    Route::delete('account-cleanup/accounts/{id}', [AccountCleanupController::class, 'destroy']);
    Route::post('account-cleanup/bulk-delete', [AccountCleanupController::class, 'bulkDelete']);
    Route::resource('compensationables', CompensationableController::class);
    Route::resource('default_codes', DefaultCodeController::class);
    Route::resource('measurements', MeasurementController::class);
    Route::resource('type_offers', OfferTypeController::class);
    Route::resource('type_products', ProductTypeController::class);
    Route::resource('pva_packs', PVAPackController::class);
    Route::get('supplier_orders/{id}/receive-prefill', [SupplierOrderController::class, 'receivePrefill']);
    Route::post('supplier_orders/{id}/close-remaining', [SupplierOrderController::class, 'closeRemaining']);
    Route::get('supplier_receipts/price-history', [SupplierReceiptController::class, 'priceHistory']);
    Route::get('supplier_receipts/pending-items', [SupplierReceiptController::class, 'pendingItems']);
    Route::post('supplier_receipts/{id}/validate', [SupplierReceiptController::class, 'validateReceiptAction']);
    Route::post('supplier_receipts/{id}/unvalidate', [SupplierReceiptController::class, 'unvalidateReceiptAction']);
    Route::resource('supplier_orders', SupplierOrderController::class);
    Route::resource('supplier_receipts', SupplierReceiptController::class);
    Route::resource('type_mouvements', MouvementTypeController::class);
    Route::get('mouvements', [MouvementController::class, 'index']);

    // C-CW-3 Warehouse Transfer lifecycle routes (declared before resource/wildcard rules)
    Route::get('transfers/source-stock', [TransfertController::class, 'sourceStock']);
    Route::get('transfers/{id}/print', [TransfertController::class, 'printTransfer']);
    Route::get('transfers/{id}/inventory-pdf', [TransfertController::class, 'inventoryPdf']);
    Route::post('transfers/{id}/dispatch', [TransfertController::class, 'dispatchTransfer']);
    Route::post('transfers/{id}/receive', [TransfertController::class, 'receiveTransfer']);
    Route::post('transfers/{id}/cancel', [TransfertController::class, 'cancelTransfer']);
    Route::get('transfers', [TransfertController::class, 'listTransfers']);
    Route::post('transfers', [TransfertController::class, 'createTransfer']);
    Route::get('transfers/{id}', [TransfertController::class, 'showTransfer']);
    Route::put('transfers/{id}', [TransfertController::class, 'updateTransfer']);
    Route::delete('transfers/{id}', [TransfertController::class, 'deleteTransfer']);

    // C-CW-5 Cycle Count routes (declared before resource/wildcard rules)
    Route::get('cycle-counts/{id}/print', [CycleCountController::class, 'print']);
    Route::put('cycle-counts/{id}/lines', [CycleCountController::class, 'updateLines']);
    Route::post('cycle-counts/{id}/scan', [CycleCountController::class, 'scan']);
    Route::post('cycle-counts/{id}/review', [CycleCountController::class, 'review']);
    Route::post('cycle-counts/{id}/approve', [CycleCountController::class, 'approve']);
    Route::post('cycle-counts/{id}/cancel', [CycleCountController::class, 'cancel']);
    Route::get('cycle-counts', [CycleCountController::class, 'index']);
    Route::post('cycle-counts', [CycleCountController::class, 'store']);
    Route::get('cycle-counts/{id}', [CycleCountController::class, 'show']);

    Route::resource('deplacements', DeplacementController::class);
    Route::resource('chargements', ChargementController::class);
    Route::resource('tranferts', TransfertController::class);
    Route::resource('returns', ReturnController::class);
    Route::resource('customer_types', CustomerTypeController::class);

    // CRM Customer Extensions
    Route::post('customers/merge', [CustomerController::class, 'merge']);
    Route::post('customers/deduplicate', [CustomerController::class, 'deduplicate']);
    Route::post('customers/{id}/log-call', [CustomerController::class, 'logCall']);
    Route::post('customers/{id}/toggle-blacklist', [CustomerController::class, 'toggleBlacklist']);
    Route::get('customers/{id}/timeline', [CustomerController::class, 'timeline']);
    Route::get('customers/counts', [CustomerController::class, 'counts']);
    Route::get('customers/export', [CustomerController::class, 'export']);

    Route::apiResource('customers', CustomerController::class);
    Route::resource('payment_types', PaymentTypeController::class);
    Route::resource('payment_methods', PaymentMethodController::class);
    Route::get('carriers/available/{cityId}', [CarrierController::class, 'availableForCity']);
    Route::put('carriers/{carrierId}/tariffs', [AccountCarrierController::class, 'upsertCityTariff']);
    Route::resource('carriers', CarrierController::class);
    Route::resource('account_carriers', AccountCarrierController::class);
    Route::resource('commission_types', CommissionTypeController::class);
    Route::resource('commissions', CommissionController::class);
    Route::resource('salaries', SalaryController::class);
    Route::resource('bonuses', BonusController::class);
    Route::get('orders/counts', [OrderController::class, 'counts']);
    Route::get('order-sync-settings', [OrderSyncSettingsController::class, 'show']);
    Route::put('order-sync-settings', [OrderSyncSettingsController::class, 'update']);
    Route::get('order-sync-settings/failures', [OrderSyncSettingsController::class, 'failures']);
    Route::post('order-sync-settings/failures/retry-bulk', [OrderSyncSettingsController::class, 'retryFailuresBulk']);
    Route::post('order-sync-settings/failures/{orderId}/retry', [OrderSyncSettingsController::class, 'retryFailure']);
    Route::get('orders/duplicates', [OrderDuplicateController::class, 'index']);
    Route::post('orders/duplicates/bulk-delete', [OrderDuplicateController::class, 'bulkDelete']);
    Route::post('orders/duplicates/merge', [OrderDuplicateController::class, 'merge']);
    Route::post('orders/duplicates/dismiss', [OrderDuplicateController::class, 'dismiss']);
    Route::post('orders/bulk-status', [OrderController::class, 'bulkStatus']);
    Route::post('orders/print-labels', [OrderController::class, 'generateBulkPdf']);
    Route::get('orders/export', [OrderController::class, 'export']);
    // order workspaces: queue counters, assignment, focus mode, team figures, WhatsApp messages
    // (declared before the resource: PUT orders/message-templates must not reach PUT orders/{order})
    Route::get('orders/queues/counts', [OrderWorkspaceController::class, 'queueCounts']);
    Route::get('orders/agents', [OrderWorkspaceController::class, 'agents']);
    Route::get('orders/agents/stats', [OrderWorkspaceController::class, 'agentStats']);
    Route::post('orders/assign', [OrderWorkspaceController::class, 'assign']);
    Route::post('orders/assign/auto', [OrderWorkspaceController::class, 'autoAssign']);
    Route::post('orders/queue/next', [OrderWorkspaceController::class, 'next']);
    Route::post('orders/{id}/release', [OrderWorkspaceController::class, 'release']);
    Route::get('orders/message-templates', [OrderWorkspaceController::class, 'templates']);
    Route::put('orders/message-templates', [OrderWorkspaceController::class, 'saveTemplates']);
    Route::get('orders/confirmation-settings', [OrderWorkspaceController::class, 'confirmationSettings']);
    Route::put('orders/confirmation-settings', [OrderWorkspaceController::class, 'saveConfirmationSettings']);
    // no GET orders/{id}: the details screen reads orders/{id}/edit
    Route::post('orders/customer-trust', [OrderController::class, 'customerTrust']);
    Route::resource('orders', OrderController::class)->except(['show']);
    Route::post('orders/{id}/sync-sheet', [OrderController::class, 'syncSheet']);
    Route::post('orders/count-by-phones', [OrderController::class, 'countByPhones']);
    Route::post('orders/exchange', [OrderController::class, 'createExchange']);
    // TikTok/CSV XLSX staging: rows are prepared here and become real orders only on create-orders.
    Route::get('order-imports/templates', [OrderImportController::class, 'templates']);
    Route::post('order-imports/templates', [OrderImportController::class, 'storeTemplate']);
    Route::put('order-imports/templates/{template}', [OrderImportController::class, 'updateTemplate']);
    Route::delete('order-imports/templates/{template}', [OrderImportController::class, 'destroyTemplate']);
    Route::get('order-imports', [OrderImportController::class, 'index']);
    Route::post('order-imports', [OrderImportController::class, 'store']);
    Route::get('order-imports/{batch}', [OrderImportController::class, 'show']);
    Route::patch('order-imports/{batch}/mapping', [OrderImportController::class, 'updateMapping']);
    Route::post('order-imports/{batch}/apply-template', [OrderImportController::class, 'applyTemplate']);
    Route::post('order-imports/{batch}/rows/bulk-update', [OrderImportController::class, 'bulkUpdateRows']);
    Route::patch('order-imports/{batch}/rows/{row}', [OrderImportController::class, 'updateRow']);
    Route::post('order-imports/{batch}/validate', [OrderImportController::class, 'validateRows']);
    Route::post('order-imports/{batch}/create-orders', [OrderImportController::class, 'createOrders']);
    Route::resource('order_statuses', OrderStatusController::class);
    Route::resource('comments', CommentController::class);
    Route::resource('subcomments', SubCommentController::class);
    Route::resource('image_types', ImageTypeController::class);
    Route::resource('role_types', RoleTypeController::class);
    Route::resource('permission_types', PermissionTypeController::class);
    Route::get('pickups/lookup-order', [PickupController::class, 'lookupOrder']);
    Route::post('pickups/preflight', [PickupController::class, 'preflight']);
    Route::patch('pickups/{id}/status', [PickupController::class, 'updateStatus']);
    Route::resource('pickups', PickupController::class);
    Route::resource('transactions', TransactionController::class);
    Route::get('shipments/lookup-return', [ShipmentController::class, 'lookupReturn']);
    Route::post('shipments/{id}/document', [ShipmentController::class, 'uploadDocument']);
    Route::resource('shipments', ShipmentController::class);
    Route::get('shipments/{id}/document', [ShipmentController::class, 'downloadDocument']);
    Route::get('shipments/print/{id}', [ShipmentController::class, 'printShipment']);
    Route::get('shipments/print/{id}/pdf', [ShipmentController::class, 'printShipmentPdf']);
    Route::resource('shipment_types', ShipmentTypeController::class);
    Route::resource('transaction_types', TransactionTypeController::class);
    Route::post('payments/workspace/expenses/{id}/link', [\App\Http\Controllers\PaymentWorkspaceController::class, 'linkHistoricalExpense']);
    Route::get('payments/workspace/export', [\App\Http\Controllers\PaymentWorkspaceController::class, 'export']);
    Route::get('payments/workspace/meta', [\App\Http\Controllers\PaymentWorkspaceController::class, 'meta']);
    Route::get('payments/workspace', [\App\Http\Controllers\PaymentWorkspaceController::class, 'index']);
    Route::post('payments/workspace/prepare', [\App\Http\Controllers\PaymentWorkspaceController::class, 'prepare']);
    Route::post('payments/workspace/order-commissions/preview', [\App\Http\Controllers\PaymentWorkspaceController::class, 'previewOrderCommission']);
    Route::post('payments/workspace/order-commissions/orders', [\App\Http\Controllers\PaymentWorkspaceController::class, 'inspectOrderCommission']);
    Route::post('payments/workspace/order-commissions', [\App\Http\Controllers\PaymentWorkspaceController::class, 'createOrderCommission']);
    Route::post('payments/workspace/bulk', [\App\Http\Controllers\PaymentWorkspaceController::class, 'bulk']);
    Route::post('payments/workspace/rules', [\App\Http\Controllers\PaymentWorkspaceController::class, 'saveRule']);
    Route::put('payments/workspace/rules/{id}', [\App\Http\Controllers\PaymentWorkspaceController::class, 'saveRule']);
    Route::post('payments/{id}/lines', [\App\Http\Controllers\PaymentWorkspaceController::class, 'addLine']);
    Route::get('payments/movements/export', [PaymentController::class, 'exportMovements']);
    Route::get('payments/movements', [PaymentController::class, 'movements']);
    Route::get('payments/beneficiaries', [PaymentController::class, 'beneficiaries']);
    Route::post('payments/{id}/calculate', [PaymentController::class, 'calculate']);
    Route::post('payments/{id}/approve', [PaymentController::class, 'approve']);
    Route::post('payments/{id}/settlements', [PaymentController::class, 'settlements']);
    Route::post('payments/{id}/reverse', [PaymentController::class, 'reverse']);
    Route::get('payments/{id}/print', [PaymentController::class, 'print']);
    Route::get('payments/{id}/history', [PaymentController::class, 'history']);
    Route::resource('payments', PaymentController::class);
    Route::get('dashboard', [DashboardController::class, 'dashboard']);
    Route::resource('dashboards', DashboardController::class);
    Route::put('restore/{entity}/{id}', [RestoreController::class, 'restore'])
        ->where('entity', '.*')
        ->where('id', '[0-9]+')
        ->name('restore');
    Route::get('import/{entity}/{id?}', [ImportController::class, 'import']);
    Route::get('old/{entity}/{id?}', [OldApiController::class, 'old']);
    Route::post('import/{entity}/{id?}', [ImportController::class, 'import']);
    Route::post('register_new_user', [RegisterController::class, 'register_new_user']);
    Route::get('filterselect/{model}/{id?}', [FilterController::class, 'filterselect']);
    // WooCommerce control panel: the stores of the account (several websites per account)
    Route::get('wc/stores', [\App\Http\Controllers\WooCommerceStoreController::class, 'index']);
    Route::post('wc/stores', [\App\Http\Controllers\WooCommerceStoreController::class, 'store']);
    Route::put('wc/stores/{id}', [\App\Http\Controllers\WooCommerceStoreController::class, 'update']);
    Route::delete('wc/stores/{id}', [\App\Http\Controllers\WooCommerceStoreController::class, 'destroy']);
    Route::post('wc/stores/{id}/test', [\App\Http\Controllers\WooCommerceStoreController::class, 'test']);
    Route::get('wc/stores/{id}/overview', [\App\Http\Controllers\WooCommerceStoreController::class, 'overview']);
    Route::get('wc/stores/{id}/products', [\App\Http\Controllers\WooCommerceProductController::class, 'index']);
    Route::get('wc/stores/{id}/products/{productId}/variations', [\App\Http\Controllers\WooCommerceProductController::class, 'variations']);
    Route::post('wc/stores/{id}/links', [\App\Http\Controllers\WooCommerceProductController::class, 'link']);
    Route::delete('wc/stores/{id}/links/{linkId}', [\App\Http\Controllers\WooCommerceProductController::class, 'unlink']);
    Route::post('wc/stores/{id}/auto-match', [\App\Http\Controllers\WooCommerceProductController::class, 'autoMatch']);
    Route::get('wc/stores/{id}/sync-workspace/analyze', [\App\Http\Controllers\WooCommerceProductController::class, 'syncWorkspaceAnalyze']);
    Route::post('wc/stores/{id}/generate-product', [\App\Http\Controllers\WooCommerceProductController::class, 'generateProduct']);
    Route::post('wc/stores/{id}/generate-variation', [\App\Http\Controllers\WooCommerceProductController::class, 'generateVariation']);
    Route::post('wc/stores/{id}/bulk-generate', [\App\Http\Controllers\WooCommerceProductController::class, 'bulkGenerate']);
    Route::get('wc/stores/{id}/orders', [\App\Http\Controllers\WooCommerceOrderController::class, 'listForStore']);
    Route::get('wc/stores/{id}/status-mappings', [\App\Http\Controllers\WooCommerceStatusController::class, 'index']);
    Route::put('wc/stores/{id}/status-mappings', [\App\Http\Controllers\WooCommerceStatusController::class, 'update']);
    Route::post('wc/stores/{id}/orders/push-status', [\App\Http\Controllers\WooCommerceStatusController::class, 'pushMany']);
    Route::post('wc/stores/{id}/orders/{wcOrderId}/push-status', [\App\Http\Controllers\WooCommerceStatusController::class, 'pushOne']);
    Route::get('wc/stores/{id}/logs', [\App\Http\Controllers\WooCommerceLogController::class, 'index']);
    Route::post('wc/stores/{id}/logs/retry-failed', [\App\Http\Controllers\WooCommerceLogController::class, 'retryFailed']);
    Route::post('wc/stores/{id}/logs/{logId}/retry', [\App\Http\Controllers\WooCommerceLogController::class, 'retry']);
    Route::get('wc/stores/{id}/quarantined-orders', [\App\Http\Controllers\WooCommerceOrderController::class, 'quarantinedForStore']);
    Route::post('wc/stores/{id}/quarantined-orders/{quarantineId}/resolve', [\App\Http\Controllers\WooCommerceOrderController::class, 'resolveQuarantined']);
    Route::post('wc/stores/{id}/orders/import-batch', [\App\Http\Controllers\WooCommerceOrderController::class, 'importBatchForStore']);
    Route::post('wc/stores/{id}/orders/import', [\App\Http\Controllers\WooCommerceOrderController::class, 'importForStore']);
    Route::post('wc/stores/{id}/orders/update-wc-status', [\App\Http\Controllers\WooCommerceOrderController::class, 'updateWcStatus']);
    Route::get('wc/stores/{id}/orders/{wcOrderId}', [\App\Http\Controllers\WooCommerceOrderController::class, 'showForStore']);
    // WooCommerce Order Management (new dedicated controller)
    Route::get('wc-orders', [\App\Http\Controllers\WooCommerceOrderController::class, 'getOrdersByStatus']);
    Route::post('wc-orders/import', [\App\Http\Controllers\WooCommerceOrderController::class, 'importOrders']);
    Route::post('wc-orders/sync-product', [\App\Http\Controllers\WooCommerceOrderController::class, 'syncProduct']);
    Route::get('wc-orders/{id}', [\App\Http\Controllers\WooCommerceOrderController::class, 'showOrder']);
    Route::get('oldsys/{model}/{id?}', [OldSysController::class, 'rest']);
    Route::post('oldsys/{model}/{id?}', [OldSysController::class, 'rest']);
    Route::post('filterselect/{model}/{id?}', [FilterController::class, 'filterselect']);
    Route::resource('customer', CustomerController::class);
    Route::resource('brand_source', SourceController::class);
    Route::resource('delivery_men', DeliveryMenController::class);
    Route::get('overviews/nav-badges', [OverviewController::class, 'navBadges']);
    Route::get('overviews/sales', [OverviewController::class, 'sales']);
    Route::get('overviews/logistics', [OverviewController::class, 'logistics']);
    Route::get('overviews/logistics/exceptions', [OverviewController::class, 'logisticsExceptions']);
    Route::get('overviews/logistics/exceptions/export', [OverviewController::class, 'logisticsExceptionsExport']);
    Route::get('overviews/logistics/cities', [OverviewController::class, 'logisticsCities']);
    Route::get('overviews/logistics/billing', [OverviewController::class, 'logisticsBilling']);
    Route::get('overviews/logistics/billing/orders', [OverviewController::class, 'logisticsBillingOrders']);
    Route::get('overviews/logistics/billing/dispute-export', [OverviewController::class, 'logisticsBillingDisputeExport']);
    Route::get('overviews/procurement', [OverviewController::class, 'procurement']);
    Route::get('overviews/catalog', [OverviewController::class, 'catalog']);
    Route::get('overviews/catalog/quality', [OverviewController::class, 'catalogQuality']);

    Route::prefix('catalog-tools')->group(function () {
        Route::get('inventory-settings', [CatalogToolsController::class, 'inventorySettings']);
        Route::put('inventory-settings', [CatalogToolsController::class, 'updateInventorySettings']);
        Route::get('picker', [CatalogToolsController::class, 'picker']);
        Route::post('hygiene/fix', [CatalogToolsController::class, 'hygieneFix']);
        Route::get('stock-alerts', [CatalogToolsController::class, 'stockAlerts']);
        Route::get('stock-reconciliation', [CatalogToolsController::class, 'stockReconciliation']);
        Route::post('stock-adjust', [CatalogToolsController::class, 'stockAdjust']);
        Route::post('generate-supplier-order', [CatalogToolsController::class, 'generateSupplierOrder']);
        Route::get('export', [CatalogToolsController::class, 'export']);
        Route::post('import', [CatalogToolsController::class, 'import']);
        Route::post('bulk-update', [CatalogToolsController::class, 'bulkUpdate']);
    });
    Route::get('overviews/finance', [OverviewController::class, 'finance']);
    Route::get('overviews/administration', [OverviewController::class, 'administration']);
    Route::post('afra/export/{id}', [AfraDeliveryController::class, 'exportPickupOrders']);

    Route::get('afra-shipping/account', [AfraShippingController::class, 'account']);
    Route::put('afra-shipping/account', [AfraShippingController::class, 'saveAccount']);
    Route::post('afra-shipping/login', [AfraShippingController::class, 'login']);
    Route::get('afra-shipping/orders', [AfraShippingController::class, 'orders']);
    Route::get('afra-shipping/cities', [AfraShippingController::class, 'cities']);
    Route::put('afra-shipping/cities', [AfraShippingController::class, 'mapCity']);
    Route::post('afra-shipping/cities/auto', [AfraShippingController::class, 'autoLinkCities']);
    Route::get('afra-shipping/cities/changes', [AfraShippingController::class, 'cityChanges']);
    Route::post('afra-shipping/cities/check', [AfraShippingController::class, 'checkCities']);
    Route::post('afra-shipping/cities/changes/{id}/resolve', [AfraShippingController::class, 'resolveCityChange']);
    Route::post('afra-shipping/cities/changes/{id}/apply-price', [AfraShippingController::class, 'applyCityPrice']);

    Route::get('notifications', [\App\Http\Controllers\NotificationController::class, 'index']);
    Route::get('notifications/poll', [\App\Http\Controllers\NotificationController::class, 'poll']);
    Route::get('notifications/preferences', [\App\Http\Controllers\NotificationController::class, 'preferences']);
    Route::put('notifications/preferences', [\App\Http\Controllers\NotificationController::class, 'updatePreferences']);
    Route::post('notifications/push-tokens', [\App\Http\Controllers\NotificationController::class, 'registerPushToken']);
    Route::delete('notifications/push-tokens', [\App\Http\Controllers\NotificationController::class, 'unregisterPushToken']);
    Route::post('notifications/read-all', [\App\Http\Controllers\NotificationController::class, 'markAllRead']);
    Route::post('notifications/{id}/read', [\App\Http\Controllers\NotificationController::class, 'markRead']);
    Route::get('afra-shipping/statuses', [AfraShippingController::class, 'statuses']);
    Route::put('afra-shipping/statuses', [AfraShippingController::class, 'mapStatus']);
    Route::post('afra-shipping/pickups/{id}/sync', [AfraShippingController::class, 'syncPickup']);
    Route::post('afra-shipping/statuses/sync', [AfraShippingController::class, 'syncStatusesNow']);
    Route::get('afra-shipping/runs/{id}', [AfraShippingController::class, 'run']);
    Route::post('afra-shipping/orders/{id}/return/retry', [AfraShippingController::class, 'retryReturn']);
    Route::post('afra-shipping/orders/{id}/resend', [AfraShippingController::class, 'resendOrder']);
    Route::post('afra-shipping/orders/match-codes', [AfraShippingController::class, 'matchCodes']);
    Route::get('afra-shipping/tracking', [AfraShippingController::class, 'tracking']);
    Route::get('afra-shipping/returns', [AfraShippingController::class, 'returns']);
    Route::get('afra-shipping/returns/lookup', [AfraShippingController::class, 'lookupReturn']);
    Route::post('afra-shipping/returns/receive', [AfraShippingController::class, 'receiveReturns']);
    Route::post('afra-shipping/payments/reconcile', [AfraShippingController::class, 'reconcilePayment']);
    Route::post('afra-shipping/payments', [AfraShippingController::class, 'createPayment']);
    // GET endpoint to fetch the questions for building the form
    Route::get('/orders/{order}/reviews/questions', [ReviewController::class, 'index']);

    // POST endpoint to submit the review form
    Route::post('/orders/{order}/reviews', [ReviewController::class, 'store']);
    Route::apiResource('review-questions', ReviewQuestionController::class);
    Route::get('/analytics/export', [AnalyticsController::class, 'export']);
    Route::get('/analytics/kpi', [AnalyticsController::class, 'kpi']);
    Route::get('/analytics/sales-vs-refusals', [AnalyticsController::class, 'salesVsRefusals']);
    Route::get('/analytics/size-matrix', [AnalyticsController::class, 'sizeMatrix']);
    Route::get('/analytics/geographic', [AnalyticsController::class, 'geographic']);
    Route::get('/analytics/refusal-reasons', [AnalyticsController::class, 'refusalReasons']);
    Route::get('/analytics/acquisition-sources', [AnalyticsController::class, 'acquisitionSources']);
    Route::get('/analytics/product-performance', [AnalyticsController::class, 'productPerformance']);

    // NextController API routes
    Route::post('next/create_order', [NextController::class, 'create_order']);
    Route::post('next/update_order', [NextController::class, 'update_order']);
    Route::post('next/cancel_order', [NextController::class, 'cancel_order']);
    Route::get('next/get_products', [NextController::class, 'get_products']);
    Route::get('next/get_product', [NextController::class, 'get_product']);
    Route::get('next/getProduct', [NextController::class, 'getProduct']);
    Route::get('next/product_attributes/{id?}', [NextController::class, 'product_attributes']);
    Route::get('next/get_product_attributes/{id?}', [NextController::class, 'product_attributes']);
    Route::get('next/get_customer/{id?}', [NextController::class, 'get_customer']);
    Route::get('next/get_customer_details/{id?}', [NextController::class, 'get_customer']);
    Route::get('next/customer/{id}', [NextController::class, 'get_customer']);
    Route::get('next/get_customers', [NextController::class, 'get_customers']);
    Route::get('next/customers', [NextController::class, 'get_customers']);
    Route::get('next/get_customers_counts', [NextController::class, 'get_customers_counts']);
    Route::get('next/customers/counts', [NextController::class, 'get_customers_counts']);
    Route::post('next/create_customer', [NextController::class, 'create_customer']);
    Route::post('next/customers', [NextController::class, 'create_customer']);
    Route::post('next/update_customer/{id?}', [NextController::class, 'update_customer']);
    Route::put('next/update_customer/{id}', [NextController::class, 'update_customer']);
    Route::delete('next/delete_customer/{id?}', [NextController::class, 'delete_customer']);
    Route::post('next/delete_customer/{id?}', [NextController::class, 'delete_customer']);
    Route::post('next/log_customer_call/{id?}', [NextController::class, 'log_customer_call']);
    Route::post('next/toggle_customer_blacklist/{id?}', [NextController::class, 'toggle_customer_blacklist']);
    Route::get('next/get_customer_timeline/{id?}', [NextController::class, 'get_customer_timeline']);
    Route::get('next/customer_timeline/{id?}', [NextController::class, 'get_customer_timeline']);
    Route::post('next/merge_customers', [NextController::class, 'merge_customers']);
    Route::post('next/deduplicate_customers', [NextController::class, 'deduplicate_customers']);

});

// Route::post('deliveryMen', [DeliveryMenController::class, 'index']);
// Route::post('old_sys', [OldSysController::class, 'index']);
// Route::post('import', [ImportController::class, 'import']);
// Route::post('importInventories', [ImportController::class, 'importInventories']);
