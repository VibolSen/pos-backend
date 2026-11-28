<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\ProductController;
use App\Http\Controllers\Api\V1\CheckoutController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\ShiftController;
use App\Http\Controllers\Api\V1\CartController;
use App\Http\Controllers\Api\V1\UserController;
use App\Http\Controllers\Api\V1\InventoryController;
use App\Http\Controllers\Api\V1\CategoryController;
use App\Http\Controllers\Api\V1\BrandController;
use App\Http\Controllers\Api\V1\CustomerController;
use App\Http\Controllers\Api\V1\SupplierController;
use App\Http\Controllers\Api\V1\OutletController;
use App\Http\Controllers\Api\V1\DepartmentController;
use App\Http\Controllers\Api\V1\EmployeeController;
use App\Http\Controllers\Api\V1\ImportController;
use App\Http\Controllers\Api\V1\SaleController;
use App\Http\Controllers\Api\V1\StockTransferController;
use App\Http\Controllers\Api\V1\PurchaseOrderController;
use App\Http\Controllers\Api\V1\ReportController;
use App\Http\Controllers\Api\V1\PromotionController;
use App\Http\Controllers\Api\V1\SettingsController;
use App\Http\Controllers\Api\V1\ExpenseController;
use App\Http\Controllers\Api\V1\AuditLogController;
use App\Http\Controllers\Api\V1\CustomerOrderController;

Route::prefix('v1')->group(function () {
    // Auth Routes
    Route::post('/auth/login', [AuthController::class, 'login']);

    // Protected POS API Routes
    Route::middleware('auth:sanctum')->group(function () {
        Route::get('/me', [AuthController::class, 'me']);
        Route::put('/me/profile', [SettingsController::class, 'updateProfile']);
        Route::get('/settings', [SettingsController::class, 'index']);
        Route::get('/customer/orders', [CustomerOrderController::class, 'myOrders']);
        Route::post('/customer/orders', [CustomerOrderController::class, 'store']);
        Route::post('/auth/logout', [AuthController::class, 'logout']);

        // Admin Dashboard Analytics (Restricted to Admin, Super Admin, Outlet Manager, Accountant)
        Route::middleware('role:admin,super_admin,outlet_manager,accountant')->group(function () {
            Route::get('/admin/dashboard/summary', [DashboardController::class, 'summary']);
            Route::get('/admin/dashboard/widgets', [DashboardController::class, 'widgets']);
            Route::get('/admin/dashboard/charts', [DashboardController::class, 'charts']);
            Route::get('/reports/financial', [ReportController::class, 'financial']);
            Route::get('/expenses', [ExpenseController::class, 'index']);
            Route::post('/expenses', [ExpenseController::class, 'store']);
            Route::put('/expenses/{id}', [ExpenseController::class, 'update']);
            Route::delete('/expenses/{id}', [ExpenseController::class, 'destroy']);
        });

        // Peoples & Operations (Restricted to Admin, Super Admin, Outlet Manager)
        Route::middleware('role:admin,super_admin,outlet_manager')->group(function () {
            // Customers
            Route::get('/customers', [CustomerController::class, 'index']);
            Route::post('/customers', [CustomerController::class, 'store']);
            Route::put('/customers/{id}', [CustomerController::class, 'update']);
            Route::delete('/customers/{id}', [CustomerController::class, 'destroy']);

            // Suppliers
            Route::get('/suppliers', [SupplierController::class, 'index']);
            Route::post('/suppliers', [SupplierController::class, 'store']);
            Route::put('/suppliers/{id}', [SupplierController::class, 'update']);
            Route::delete('/suppliers/{id}', [SupplierController::class, 'destroy']);

            // Outlets / Stores
            Route::get('/outlets', [OutletController::class, 'index']);
            Route::post('/outlets', [OutletController::class, 'store']);
            Route::put('/outlets/{id}', [OutletController::class, 'update']);
            Route::delete('/outlets/{id}', [OutletController::class, 'destroy']);

            // HRM Departments & Employees
            Route::get('/departments', [DepartmentController::class, 'index']);
            Route::post('/departments', [DepartmentController::class, 'store']);
            Route::put('/departments/{id}', [DepartmentController::class, 'update']);
            Route::delete('/departments/{id}', [DepartmentController::class, 'destroy']);

            Route::get('/employees', [EmployeeController::class, 'index']);
            Route::post('/employees', [EmployeeController::class, 'store']);
            Route::put('/employees/{id}', [EmployeeController::class, 'update']);
            Route::delete('/employees/{id}', [EmployeeController::class, 'destroy']);

            // Promotions & Coupons
            Route::get('/promotions', [PromotionController::class, 'index']);
            Route::post('/promotions', [PromotionController::class, 'store']);
            Route::put('/promotions/{id}', [PromotionController::class, 'update']);
            Route::delete('/promotions/{id}', [PromotionController::class, 'destroy']);

            // System Settings
            Route::put('/settings', [SettingsController::class, 'update']);
        });

        // Inventory Operations (Restricted to Admin, Super Admin, Outlet Manager, Inventory Clerk)
        Route::middleware('role:admin,super_admin,outlet_manager,inventory_clerk')->group(function () {
            Route::get('/inventory/balances', [InventoryController::class, 'balances']);
            Route::get('/inventory/movements', [InventoryController::class, 'movements']);
            Route::get('/inventory/expired', [InventoryController::class, 'expired']);
            Route::post('/inventory/receive', [InventoryController::class, 'receive']);
            Route::post('/inventory/adjust', [InventoryController::class, 'adjust']);
            Route::get('/inventory/transfers', [StockTransferController::class, 'index']);
            Route::post('/inventory/transfers', [StockTransferController::class, 'store']);
            Route::post('/inventory/transfers/{id}/receive', [StockTransferController::class, 'receive']);

            // Purchase Orders
            Route::get('/purchase-orders', [PurchaseOrderController::class, 'index']);
            Route::get('/purchase-orders/{id}', [PurchaseOrderController::class, 'show']);
            Route::post('/purchase-orders', [PurchaseOrderController::class, 'store']);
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
        Route::middleware('role:admin,super_admin,outlet_manager,inventory_clerk')->group(function () {
            Route::post('/import/{resource}', [ImportController::class, 'import']);
        });

        // User & Staff RBAC Management (Restricted to Admin & Super Admin)
        Route::middleware('role:admin,super_admin')->group(function () {
            Route::get('/audit-logs', [AuditLogController::class, 'index']);
            Route::get('/users', [UserController::class, 'index']);
            Route::get('/roles/permissions', [UserController::class, 'permissions']);
            Route::post('/users', [UserController::class, 'store']);
            Route::put('/users/{id}', [UserController::class, 'update']);
            Route::post('/users/{id}/reset-password', [UserController::class, 'resetPassword']);
            Route::delete('/users/{id}', [UserController::class, 'destroy']);
        });

        // Supervisor PIN Verification Override
        Route::post('/auth/verify-pin', [UserController::class, 'verifyPin']);

        // Catalog & Barcode Scanner (Accessible to all authenticated staff & clerks)
        Route::get('/products', [ProductController::class, 'index']);
        Route::get('/products/{id}', [ProductController::class, 'show']);
        Route::get('/barcodes/{code}', [ProductController::class, 'showByBarcode']);

        // Product Catalog Management (Restricted to Inventory Clerk, Outlet Manager, Admin, Super Admin)
        Route::middleware('role:inventory_clerk,outlet_manager,admin,super_admin')->group(function () {
            Route::post('/products', [ProductController::class, 'store']);
            Route::put('/products/{id}', [ProductController::class, 'update']);
            Route::delete('/products/{id}', [ProductController::class, 'destroy']);
        });

        // Shift & Cash Drawer Management
        Route::get('/shifts/active', [ShiftController::class, 'active']);
        Route::post('/shifts/open', [ShiftController::class, 'open']);
        Route::post('/shifts/{id}/cash-movement', [ShiftController::class, 'cashMovement']);
        Route::post('/shifts/{id}/close', [ShiftController::class, 'close']);

        Route::middleware('role:admin,super_admin,outlet_manager,supervisor,accountant')->group(function () {
            Route::get('/shifts', [ShiftController::class, 'index']);
            Route::get('/shifts/{id}/z-report', [ShiftController::class, 'zReport']);
        });

        // Cart Holding & Resuming
        Route::post('/carts/hold', [CartController::class, 'hold']);
        Route::get('/carts/held', [CartController::class, 'held']);
        Route::post('/carts/held/{id}/resume', [CartController::class, 'resume']);
        Route::delete('/carts/held/{id}', [CartController::class, 'destroy']);

        // Checkout & Sales (Restricted to Cashier, Supervisor, Manager, Admin, Super Admin)
        Route::middleware('role:cashier,supervisor,outlet_manager,admin,super_admin')->group(function () {
            Route::post('/promotions/validate', [PromotionController::class, 'validateCode']);
            Route::get('/pos/customers', [CustomerController::class, 'index']);
            Route::get('/sales', [SaleController::class, 'index']);
            Route::get('/sales/{id}', [SaleController::class, 'show']);
            Route::post('/sales', [CheckoutController::class, 'store']);
        });

        // Refunds & Voids (Restricted to Supervisor, Outlet Manager, Admin, Super Admin)
        Route::middleware('role:supervisor,outlet_manager,admin,super_admin')->group(function () {
            Route::post('/sales/{id}/refund', [SaleController::class, 'refund']);
            Route::post('/sales/{id}/void', [SaleController::class, 'void']);
        });
    });
});
