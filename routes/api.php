<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\V1\AuditLogController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BatchController;
use App\Http\Controllers\Api\V1\BrandController;
use App\Http\Controllers\Api\V1\CartController;
use App\Http\Controllers\Api\V1\CategoryController;
use App\Http\Controllers\Api\V1\CheckoutController;
use App\Http\Controllers\Api\V1\CustomerController;
use App\Http\Controllers\Api\V1\CustomerOrderController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\DepartmentController;
use App\Http\Controllers\Api\V1\EmployeeController;
use App\Http\Controllers\Api\V1\EmvPaymentController;
use App\Http\Controllers\Api\V1\ExpenseController;
use App\Http\Controllers\Api\V1\FranchiseController;
use App\Http\Controllers\Api\V1\GiftCardController;
use App\Http\Controllers\Api\V1\ImportController;
use App\Http\Controllers\Api\V1\IntegrationController;
use App\Http\Controllers\Api\V1\InventoryController;
use App\Http\Controllers\Api\V1\OfflineSyncController;
use App\Http\Controllers\Api\V1\OutletController;
use App\Http\Controllers\Api\V1\OverrideController;
use App\Http\Controllers\Api\V1\ProductController;
use App\Http\Controllers\Api\V1\ProductUnitController;
use App\Http\Controllers\Api\V1\PromotionController;
use App\Http\Controllers\Api\V1\PurchaseOrderController;
use App\Http\Controllers\Api\V1\ReceiptDispatchController;
use App\Http\Controllers\Api\V1\ReportController;
use App\Http\Controllers\Api\V1\RestaurantController;
use App\Http\Controllers\Api\V1\SaleController;
use App\Http\Controllers\Api\V1\SettingsController;
use App\Http\Controllers\Api\V1\ShiftController;
use App\Http\Controllers\Api\V1\StockTransferController;
use App\Http\Controllers\Api\V1\SupplierController;
use App\Http\Controllers\Api\V1\UploadController;
use App\Http\Controllers\Api\V1\UserController;

Route::prefix('v1')->group(function () {
    // Auth Routes
    Route::post('/auth/login', [AuthController::class, 'login']);
    Route::post('/auth/pin-login', [AuthController::class, 'pinLogin']);
    Route::post('/auth/biometric-login', [AuthController::class, 'biometricLogin']);

    // Protected POS API Routes
    Route::middleware('auth:sanctum')->group(function () {
        Route::get('/me', [AuthController::class, 'me']);
        Route::put('/me/profile', [SettingsController::class, 'updateProfile']);
        Route::post('/me/avatar', [UploadController::class, 'uploadMyAvatar']);
        Route::delete('/me/avatar', [UploadController::class, 'deleteMyAvatar']);
        Route::get('/auth/biometrics', [AuthController::class, 'listBiometrics']);
        Route::post('/auth/biometrics/register', [AuthController::class, 'registerBiometric']);
        Route::delete('/auth/biometrics/{id}', [AuthController::class, 'deleteBiometric']);
        Route::get('/security/sessions', [AuthController::class, 'listSessions']);
        Route::delete('/security/sessions/{id}', [AuthController::class, 'revokeSession']);
        Route::post('/security/sessions/revoke-all', [AuthController::class, 'revokeAllOtherSessions']);
        Route::get('/security/alerts', [AuthController::class, 'securityAlerts'])->middleware('permission:settings.manage,users.manage');
        Route::get('/settings', [SettingsController::class, 'index']);
        Route::get('/pos/tile-layout', [SettingsController::class, 'getTileLayout']);
        Route::put('/pos/tile-layout', [SettingsController::class, 'saveTileLayout']);
        Route::get('/tenant/modules', [FranchiseController::class, 'modules']);
        Route::get('/reports/leaderboard', [ReportController::class, 'leaderboard']);
        Route::get('/customer/orders', [CustomerOrderController::class, 'myOrders']);
        Route::post('/customer/orders', [CustomerOrderController::class, 'store']);
        Route::put('/customer/orders/{id}', [CustomerOrderController::class, 'update']);
        Route::delete('/customer/orders/{id}', [CustomerOrderController::class, 'destroy']);
        Route::post('/auth/logout', [AuthController::class, 'logout']);

        // Admin Dashboard Analytics & Financial Reports
        Route::middleware('permission:reports.view,expenses.view')->group(function () {
            Route::get('/admin/dashboard/summary', [DashboardController::class, 'summary']);
            Route::get('/admin/dashboard/widgets', [DashboardController::class, 'widgets']);
            Route::get('/admin/dashboard/charts', [DashboardController::class, 'charts']);
            Route::get('/reports/financial', [ReportController::class, 'financial']);
            Route::get('/reports/reason-codes', [ReportController::class, 'reasonCodes']);
            Route::get('/franchise/royalties', [FranchiseController::class, 'royalties']);
            Route::get('/expenses', [ExpenseController::class, 'index']);
            Route::post('/expenses', [ExpenseController::class, 'store']);
            Route::put('/expenses/{id}', [ExpenseController::class, 'update']);
            Route::delete('/expenses/{id}', [ExpenseController::class, 'destroy']);
        });

        // Peoples & Operations
        Route::middleware('permission:operations.manage')->group(function () {
            // Customers
            Route::get('/customers', [CustomerController::class, 'index']);
            Route::get('/customers/{id}', [CustomerController::class, 'show']);
            Route::post('/customers', [CustomerController::class, 'store']);
            Route::put('/customers/{id}', [CustomerController::class, 'update']);
            Route::delete('/customers/{id}', [CustomerController::class, 'destroy']);

            // Suppliers
            Route::get('/suppliers', [SupplierController::class, 'index']);
            Route::get('/suppliers/{id}', [SupplierController::class, 'show']);
            Route::post('/suppliers', [SupplierController::class, 'store']);
            Route::put('/suppliers/{id}', [SupplierController::class, 'update']);
            Route::delete('/suppliers/{id}', [SupplierController::class, 'destroy']);

            // Outlets / Stores
            Route::get('/outlets', [OutletController::class, 'index']);
            Route::get('/outlets/{id}', [OutletController::class, 'show']);
            Route::post('/outlets', [OutletController::class, 'store']);
            Route::put('/outlets/{id}', [OutletController::class, 'update']);
            Route::delete('/outlets/{id}', [OutletController::class, 'destroy']);

            // HRM Departments & Employees
            Route::get('/departments', [DepartmentController::class, 'index']);
            Route::post('/departments', [DepartmentController::class, 'store']);
            Route::put('/departments/{id}', [DepartmentController::class, 'update']);
            Route::delete('/departments/{id}', [DepartmentController::class, 'destroy']);

            Route::get('/employees', [EmployeeController::class, 'index']);
            Route::get('/employees/{id}', [EmployeeController::class, 'show']);
            Route::post('/employees', [EmployeeController::class, 'store']);
            Route::post('/employees/post-payroll', [EmployeeController::class, 'postPayroll']);
            Route::put('/employees/{id}', [EmployeeController::class, 'update']);
            Route::delete('/employees/{id}', [EmployeeController::class, 'destroy']);

            // Promotions & Coupons
            Route::get('/promotions', [PromotionController::class, 'index']);
            Route::post('/promotions', [PromotionController::class, 'store']);
            Route::put('/promotions/{id}', [PromotionController::class, 'update']);
            Route::delete('/promotions/{id}', [PromotionController::class, 'destroy']);
        });

        // Media Uploads (MinIO Only)
        Route::middleware('permission:catalog.manage,settings.manage,operations.manage,users.manage')->group(function () {
            Route::post('/uploads/image', [UploadController::class, 'uploadImage']);
            Route::delete('/uploads/image', [UploadController::class, 'deleteImage']);
        });

        // System Settings, Tenant Modules & Integrations
        Route::middleware('permission:settings.manage')->group(function () {
            Route::put('/settings', [SettingsController::class, 'update']);
            Route::put('/tenant/modules', [FranchiseController::class, 'updateModules']);
            Route::post('/integrations/erp/export-gl', [IntegrationController::class, 'exportGl']);
            Route::post('/integrations/ecommerce/sync', [IntegrationController::class, 'syncEcommerce']);
            Route::get('/integrations/logs', [IntegrationController::class, 'logs']);
        });

        // Inventory Operations & Catalog Taxonomies
        Route::middleware('permission:inventory.adjust,catalog.manage')->group(function () {
            Route::get('/inventory/balances', [InventoryController::class, 'balances']);
            Route::get('/inventory/movements', [InventoryController::class, 'movements']);
            Route::get('/inventory/expired', [InventoryController::class, 'expired']);
            Route::get('/inventory/batches', [BatchController::class, 'index']);
            Route::post('/inventory/batches', [BatchController::class, 'store']);
            Route::put('/inventory/batches/{id}', [BatchController::class, 'update']);
            Route::delete('/inventory/batches/{id}', [BatchController::class, 'destroy']);
            Route::get('/inventory/units', [ProductUnitController::class, 'index']);
            Route::post('/inventory/units', [ProductUnitController::class, 'store']);
            Route::put('/inventory/units/{id}', [ProductUnitController::class, 'update']);
            Route::delete('/inventory/units/{id}', [ProductUnitController::class, 'destroy']);
            Route::post('/inventory/receive', [InventoryController::class, 'receive']);
            Route::post('/inventory/adjust', [InventoryController::class, 'adjust']);
            Route::get('/inventory/transfers', [StockTransferController::class, 'index']);
            Route::get('/inventory/transfers/{id}', [StockTransferController::class, 'show']);
            Route::post('/inventory/transfers', [StockTransferController::class, 'store']);
            Route::put('/inventory/transfers/{id}', [StockTransferController::class, 'update']);
            Route::delete('/inventory/transfers/{id}', [StockTransferController::class, 'destroy']);
            Route::post('/inventory/transfers/{id}/receive', [StockTransferController::class, 'receive']);

            // Purchase Orders
            Route::get('/purchase-orders', [PurchaseOrderController::class, 'index']);
            Route::get('/purchase-orders/{id}', [PurchaseOrderController::class, 'show']);
            Route::post('/purchase-orders', [PurchaseOrderController::class, 'store']);
            Route::put('/purchase-orders/{id}', [PurchaseOrderController::class, 'update']);
            Route::delete('/purchase-orders/{id}', [PurchaseOrderController::class, 'destroy']);
            Route::post('/purchase-orders/{id}/status', [PurchaseOrderController::class, 'updateStatus']);
            Route::post('/purchase-orders/{id}/receive', [PurchaseOrderController::class, 'receive']);
            
            // Categories & Sub Categories CRUD
            Route::get('/categories', [CategoryController::class, 'index']);
            Route::post('/categories', [CategoryController::class, 'store']);
            Route::put('/categories/{id}', [CategoryController::class, 'update']);
            Route::delete('/categories/{id}', [CategoryController::class, 'destroy']);

            // Brands CRUD
            Route::get('/brands', [BrandController::class, 'index']);
            Route::post('/brands', [BrandController::class, 'store']);
            Route::put('/brands/{id}', [BrandController::class, 'update']);
            Route::delete('/brands/{id}', [BrandController::class, 'destroy']);
        });

        // Bulk Spreadsheet Import (Products/Categories/Brands/Customers/Suppliers/Employees)
        Route::middleware('permission:inventory.adjust,catalog.manage')->group(function () {
            Route::post('/import/{resource}', [ImportController::class, 'import']);
        });

        // User & Staff RBAC Management
        Route::middleware('permission:users.manage')->group(function () {
            Route::get('/audit-logs', [AuditLogController::class, 'index']);
            Route::get('/users', [UserController::class, 'index']);
            Route::get('/users/{id}', [UserController::class, 'show']);
            Route::get('/roles/permissions', [UserController::class, 'permissions']);
            Route::post('/roles', [UserController::class, 'storeRole']);
            Route::put('/roles/permissions/{role}', [UserController::class, 'updatePermissions']);
            Route::delete('/roles/{role}', [UserController::class, 'destroyRole']);
            Route::post('/users', [UserController::class, 'store']);
            Route::put('/users/{id}', [UserController::class, 'update']);
            Route::post('/users/{id}/reset-password', [UserController::class, 'resetPassword']);
            Route::delete('/users/{id}', [UserController::class, 'destroy']);
        });

        // Supervisor PIN Verification & Remote QR Override
        Route::post('/auth/verify-pin', [UserController::class, 'verifyPin']);
        Route::post('/auth/override-requests', [OverrideController::class, 'createRequest']);
        Route::get('/auth/override-requests/{token}', [OverrideController::class, 'status']);
        Route::post('/auth/override-requests/{token}/approve', [OverrideController::class, 'approve']);

        // Restaurant / F&B Tables, Modifiers & KDS
        Route::get('/restaurant/tables', [RestaurantController::class, 'tablesIndex']);
        Route::post('/restaurant/tables', [RestaurantController::class, 'tablesStore']);
        Route::put('/restaurant/tables/{id}', [RestaurantController::class, 'tablesUpdate']);
        Route::delete('/restaurant/tables/{id}', [RestaurantController::class, 'tablesDestroy']);
        Route::patch('/restaurant/tables/{id}/status', [RestaurantController::class, 'tablesStatus']);
        Route::post('/restaurant/tables/{id}/transfer', [RestaurantController::class, 'tablesTransfer']);
        Route::get('/restaurant/modifiers', [RestaurantController::class, 'modifiersIndex']);
        Route::post('/restaurant/modifiers', [RestaurantController::class, 'modifiersStore']);
        Route::delete('/restaurant/modifiers/{id}', [RestaurantController::class, 'modifiersDestroy']);
        Route::get('/kds/orders', [RestaurantController::class, 'kdsIndex']);
        Route::post('/kds/orders', [RestaurantController::class, 'kdsStore']);
        Route::patch('/kds/orders/{id}/status', [RestaurantController::class, 'kdsUpdateStatus']);

        // Catalog & Barcode Scanner (Accessible to all authenticated staff & clerks)
        Route::get('/products', [ProductController::class, 'index']);
        Route::get('/products/{id}', [ProductController::class, 'show']);
        Route::get('/barcodes/{code}', [ProductController::class, 'showByBarcode']);
        Route::get('/inventory/sync', [OfflineSyncController::class, 'syncInventory']);

        // Gift Cards
        Route::get('/gift-cards', [GiftCardController::class, 'index']);
        Route::get('/gift-cards/code/{code}', [GiftCardController::class, 'lookup']);
        Route::post('/gift-cards', [GiftCardController::class, 'store']);
        Route::put('/gift-cards/{id}', [GiftCardController::class, 'update']);
        Route::delete('/gift-cards/{id}', [GiftCardController::class, 'destroy']);
        Route::post('/gift-cards/{id}/topup', [GiftCardController::class, 'topup']);
        Route::post('/gift-cards/{id}/redeem', [GiftCardController::class, 'redeem']);

        // Product Catalog Management
        Route::middleware('permission:catalog.manage')->group(function () {
            Route::post('/products', [ProductController::class, 'store']);
            Route::put('/products/{id}', [ProductController::class, 'update']);
            Route::delete('/products/{id}', [ProductController::class, 'destroy']);
        });

        // Shift & Cash Drawer Management
        Route::get('/shifts/active', [ShiftController::class, 'active']);
        Route::post('/shifts/open', [ShiftController::class, 'open']);
        Route::post('/shifts/{id}/cash-movement', [ShiftController::class, 'cashMovement']);
        Route::post('/shifts/{id}/close', [ShiftController::class, 'close']);

        Route::middleware('permission:reports.view,sales.void')->group(function () {
            Route::get('/shifts', [ShiftController::class, 'index']);
            Route::get('/shifts/{id}/z-report', [ShiftController::class, 'zReport']);
        });

        // Cart Holding & Resuming
        Route::post('/carts/hold', [CartController::class, 'hold']);
        Route::get('/carts/held', [CartController::class, 'held']);
        Route::post('/carts/held/{id}/resume', [CartController::class, 'resume']);
        Route::delete('/carts/held/{id}', [CartController::class, 'destroy']);

        // Checkout & Sales
        Route::middleware('permission:sales.create')->group(function () {
            Route::post('/promotions/validate', [PromotionController::class, 'validateCode']);
            Route::post('/promotions/evaluate', [PromotionController::class, 'evaluate']);
            Route::get('/pos/customers', [CustomerController::class, 'index']);
            Route::get('/sales', [SaleController::class, 'index']);
            Route::get('/sales/{id}', [SaleController::class, 'show']);
            Route::post('/sales', [CheckoutController::class, 'store']);
            Route::post('/sales/sync', [OfflineSyncController::class, 'syncSales']);
            Route::post('/sales/{id}/dispatch-receipt', [ReceiptDispatchController::class, 'dispatchReceipt']);
            Route::post('/sales/{id}/print-escpos', [ReceiptDispatchController::class, 'printEscPos']);
            Route::post('/payments/emv/authorize', [EmvPaymentController::class, 'authorizePayment']);
            Route::get('/payments/emv/{reference}', [EmvPaymentController::class, 'status']);
        });

        // Refunds & Voids
        Route::middleware('permission:sales.refund,sales.void')->group(function () {
            Route::post('/sales/{id}/refund', [SaleController::class, 'refund']);
            Route::post('/sales/{id}/void', [SaleController::class, 'void']);
        });
    });
});
