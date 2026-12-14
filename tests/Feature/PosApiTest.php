<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class PosApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_inactive_user_cannot_login(): void
    {
        $cashier = User::where('email', 'cashier@pos.com')->firstOrFail();
        DB::table('users')->where('id', $cashier->id)->update(['is_active' => false]);

        $response = $this->postJson('/api/v1/auth/login', [
            'email' => 'cashier@pos.com',
            'password' => 'password',
        ]);

        $response->assertStatus(403);
    }

    public function test_cashier_cannot_access_admin_endpoints(): void
    {
        $cashier = User::where('email', 'cashier@pos.com')->firstOrFail();

        $this->actingAs($cashier)
            ->getJson('/api/v1/admin/dashboard/summary')
            ->assertStatus(403);

        $this->actingAs($cashier)
            ->getJson('/api/v1/users')
            ->assertStatus(403);
    }

    public function test_shift_open_checkout_idempotency_and_close(): void
    {
        $cashier = User::where('email', 'cashier@pos.com')->firstOrFail();
        $outletId = DB::table('outlets')->value('id');
        $registerId = DB::table('registers')->value('id');
        $product = DB::table('products')->where('sku', 'BEV-AME-01')->first();

        // 1. Open shift
        $openRes = $this->actingAs($cashier)->postJson('/api/v1/shifts/open', [
            'opening_float' => 100.00,
            'outlet_id' => $outletId,
            'register_id' => $registerId,
        ]);
        $openRes->assertStatus(201);
        $shiftId = $openRes->json('data.id');

        // 2. Reject excessive discount
        $badSale = $this->actingAs($cashier)->postJson('/api/v1/sales', [
            'outlet_id' => $outletId,
            'register_id' => $registerId,
            'shift_id' => $shiftId,
            'idempotency_key' => 'bad-sale-1',
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'tender_type' => 'cash',
            'discount_total' => 999.00,
        ]);
        $badSale->assertStatus(400);

        // 3. Valid sale + idempotency
        $payload = [
            'outlet_id' => $outletId,
            'register_id' => $registerId,
            'shift_id' => $shiftId,
            'idempotency_key' => 'sale-key-123',
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
            'tender_type' => 'cash',
        ];

        $saleRes = $this->actingAs($cashier)->postJson('/api/v1/sales', $payload);
        $saleRes->assertStatus(201)->assertJsonPath('data.is_duplicate', false);

        $dupRes = $this->actingAs($cashier)->postJson('/api/v1/sales', $payload);
        $dupRes->assertStatus(200)->assertJsonPath('data.is_duplicate', true);

        $balance = DB::table('inventory_balances')
            ->where('outlet_id', $outletId)
            ->where('product_id', $product->id)
            ->first();
        $this->assertEquals(98, (float) $balance->on_hand);
        $this->assertEquals(98, (float) $balance->available);

        // 4. Active shift & close shift (tender_type = cash)
        $activeRes = $this->actingAs($cashier)->getJson('/api/v1/shifts/active');
        $activeRes->assertStatus(200)
            ->assertJsonPath('data.summary.cash_sales', 5)
            ->assertJsonPath('data.summary.expected_cash', 105);

        $closeRes = $this->actingAs($cashier)->postJson("/api/v1/shifts/{$shiftId}/close", [
            'counted_cash' => 105.00,
        ]);
        $closeRes->assertStatus(200)
            ->assertJsonPath('data.cash_variance', 0);
    }

    public function test_inventory_receive_adjust_expired_and_barcode_lookup(): void
    {
        $admin = User::where('email', 'superadmin@pos.com')->firstOrFail();
        $outletId = DB::table('outlets')->value('id');
        $product = DB::table('products')->where('sku', 'BEV-LAT-01')->first();

        DB::table('products')->where('id', $product->id)->update([
            'barcode' => '885000111222',
            'expiry_date' => now()->addDays(5)->toDateString(),
        ]);

        $this->actingAs($admin)
            ->getJson('/api/v1/barcodes/885000111222')
            ->assertStatus(200)
            ->assertJsonPath('data.id', $product->id);

        $this->actingAs($admin)
            ->postJson('/api/v1/inventory/receive', [
                'outlet_id' => $outletId,
                'items' => [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 1.4]],
            ])
            ->assertStatus(200);

        $this->actingAs($admin)
            ->postJson('/api/v1/inventory/adjust', [
                'outlet_id' => $outletId,
                'product_id' => $product->id,
                'quantity' => 3,
                'type' => 'decrement',
                'reason' => 'damaged',
            ])
            ->assertStatus(200);

        $this->actingAs($admin)
            ->getJson("/api/v1/inventory/balances?outlet_id={$outletId}")
            ->assertStatus(200);

        $this->actingAs($admin)
            ->getJson("/api/v1/inventory/movements?outlet_id={$outletId}")
            ->assertStatus(200);

        $this->actingAs($admin)
            ->getJson("/api/v1/inventory/expired?outlet_id={$outletId}")
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');
    }

    public function test_user_pin_is_hidden_and_hashed(): void
    {
        $admin = User::where('email', 'superadmin@pos.com')->firstOrFail();

        $createRes = $this->actingAs($admin)->postJson('/api/v1/users', [
            'name' => 'Sup Test',
            'email' => 'sup.test@pos.com',
            'password' => 'secret123',
            'role' => 'supervisor',
            'pin_code' => '9876',
        ]);
        $createRes->assertStatus(201);

        $usersRes = $this->actingAs($admin)->getJson('/api/v1/users');
        $usersRes->assertStatus(200);
        $this->assertArrayNotHasKey('pin_code', $usersRes->json('data.0'));

        $storedPin = DB::table('users')->where('email', 'sup.test@pos.com')->value('pin_code');
        $this->assertTrue(Hash::check('9876', $storedPin));

        $this->actingAs($admin)
            ->postJson('/api/v1/auth/verify-pin', ['pin_code' => '9876'])
            ->assertStatus(200)
            ->assertJsonPath('data.role', 'supervisor');
    }

    public function test_held_carts_db_persistence_and_resume(): void
    {
        $cashier = User::where('email', 'cashier@pos.com')->firstOrFail();
        $product = DB::table('products')->where('sku', 'BEV-AME-01')->first();

        $holdRes = $this->actingAs($cashier)->postJson('/api/v1/carts/hold', [
            'items' => [[
                'product_id' => $product->id,
                'name' => $product->name,
                'price' => 2.50,
                'qty' => 2,
            ]],
            'customer_name' => 'Walk-in',
        ]);
        $holdRes->assertStatus(201);
        $holdCode = $holdRes->json('data.id');

        $this->actingAs($cashier)
            ->getJson('/api/v1/carts/held')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');

        $this->actingAs($cashier)
            ->postJson("/api/v1/carts/held/{$holdCode}/resume")
            ->assertStatus(200)
            ->assertJsonPath('data.id', $holdCode);

        $this->actingAs($cashier)
            ->getJson('/api/v1/carts/held')
            ->assertStatus(200)
            ->assertJsonCount(0, 'data');
    }

    public function test_sale_refund_and_void_restore_inventory(): void
    {
        $admin = User::where('email', 'superadmin@pos.com')->firstOrFail();
        $outletId = DB::table('outlets')->value('id');
        $registerId = DB::table('registers')->value('id');
        $product = DB::table('products')->where('sku', 'SNK-CRO-01')->first();

        $sale1 = $this->actingAs($admin)->postJson('/api/v1/sales', [
            'outlet_id' => $outletId,
            'register_id' => $registerId,
            'idempotency_key' => 'refund-test-1',
            'items' => [['product_id' => $product->id, 'quantity' => 5]],
            'tender_type' => 'cash',
        ])->assertStatus(201);
        $sale1Id = $sale1->json('data.sale.id');

        $this->actingAs($admin)
            ->postJson("/api/v1/sales/{$sale1Id}/refund", ['reason' => 'Customer returned'])
            ->assertStatus(200);

        $balance = DB::table('inventory_balances')
            ->where('outlet_id', $outletId)
            ->where('product_id', $product->id)
            ->first();
        $this->assertEquals(100, (float) $balance->on_hand);

        $sale2 = $this->actingAs($admin)->postJson('/api/v1/sales', [
            'outlet_id' => $outletId,
            'register_id' => $registerId,
            'idempotency_key' => 'void-test-1',
            'items' => [['product_id' => $product->id, 'quantity' => 3]],
            'tender_type' => 'cash',
        ])->assertStatus(201);
        $sale2Id = $sale2->json('data.sale.id');

        $this->actingAs($admin)
            ->postJson("/api/v1/sales/{$sale2Id}/void", ['reason' => 'Cashier mistake'])
            ->assertStatus(200);

        $balanceAfterVoid = DB::table('inventory_balances')
            ->where('outlet_id', $outletId)
            ->where('product_id', $product->id)
            ->first();
        $this->assertEquals(100, (float) $balanceAfterVoid->on_hand);
    }

    public function test_stock_transfer_and_crud_endpoints(): void
    {
        $admin = User::where('email', 'superadmin@pos.com')->firstOrFail();
        $fromOutletId = DB::table('outlets')->value('id');
        $product = DB::table('products')->where('sku', 'BEV-AME-01')->first();

        $outlet2Res = $this->actingAs($admin)->postJson('/api/v1/outlets', [
            'name' => 'Siem Reap Branch',
            'code' => 'SR-01',
        ])->assertStatus(201);
        $toOutletId = $outlet2Res->json('data.id');

        $transferRes = $this->actingAs($admin)->postJson('/api/v1/inventory/transfers', [
            'from_outlet_id' => $fromOutletId,
            'to_outlet_id' => $toOutletId,
            'items' => [['product_id' => $product->id, 'quantity' => 15]],
        ])->assertStatus(201);
        $transferId = $transferRes->json('data.id');

        $this->actingAs($admin)
            ->postJson("/api/v1/inventory/transfers/{$transferId}/receive")
            ->assertStatus(200);

        $destBalance = DB::table('inventory_balances')
            ->where('outlet_id', $toOutletId)
            ->where('product_id', $product->id)
            ->first();
        $this->assertEquals(15, (float) $destBalance->on_hand);

        // CRUD & Dashboard smoke checks
        $this->actingAs($admin)->postJson('/api/v1/categories', ['name' => 'Desserts'])->assertStatus(201);
        $this->actingAs($admin)->postJson('/api/v1/brands', ['name' => 'Kofi'])->assertStatus(201);
        $this->actingAs($admin)->postJson('/api/v1/customers', ['name' => 'Sokha'])->assertStatus(201);
        $this->actingAs($admin)->postJson('/api/v1/suppliers', ['name' => 'Bean Co'])->assertStatus(201);
        $dept = $this->actingAs($admin)->postJson('/api/v1/departments', ['name' => 'Sales', 'code' => 'SLS'])->assertStatus(201);
        $this->actingAs($admin)->postJson('/api/v1/employees', [
            'first_name' => 'Dara',
            'last_name' => 'Chan',
            'department_id' => $dept->json('data.id'),
            'designation' => 'Cashier',
            'employment_type' => 'Full-time',
        ])->assertStatus(201);

        $this->actingAs($admin)->getJson('/api/v1/admin/dashboard/summary')->assertStatus(200);
        $this->actingAs($admin)->getJson('/api/v1/admin/dashboard/widgets')->assertStatus(200);
        $this->actingAs($admin)->getJson('/api/v1/admin/dashboard/charts')->assertStatus(200);
    }

    public function test_bulk_spreadsheet_import_endpoint(): void
    {
        $admin = User::where('email', 'superadmin@pos.com')->firstOrFail();

        $this->actingAs($admin)
            ->postJson('/api/v1/import/products', [
                'rows' => [
                    [
                        'name' => 'Iced Matcha',
                        'sku' => 'BEV-MAT-01',
                        'selling_price' => 3.75,
                        'cost_price' => 1.50,
                        'category_name' => 'Beverages',
                        'initial_stock' => 25,
                    ],
                ],
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.created', 1);

        $this->assertDatabaseHas('products', ['sku' => 'BEV-MAT-01', 'name' => 'Iced Matcha']);

        $this->actingAs($admin)
            ->postJson('/api/v1/import/customers', [
                'rows' => [
                    ['name' => 'Import Customer', 'email' => 'import.cust@example.com', 'loyalty_points' => 20],
                ],
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.created', 1);
    }

    public function test_extended_pos_modules_endpoints(): void
    {
        $admin = User::where('email', 'superadmin@pos.com')->firstOrFail();
        $outletId = DB::table('outlets')->value('id');
        $registerId = DB::table('registers')->value('id');
        $product = DB::table('products')->where('sku', 'BEV-AME-01')->first();

        // 1. Shift & Z-Report + Split Tender
        $shift = $this->actingAs($admin)->postJson('/api/v1/shifts/open', [
            'opening_float' => 50,
            'outlet_id' => $outletId,
            'register_id' => $registerId,
        ])->assertStatus(201);
        $shiftId = $shift->json('data.id');

        $this->actingAs($admin)->postJson('/api/v1/sales', [
            'outlet_id' => $outletId,
            'register_id' => $registerId,
            'shift_id' => $shiftId,
            'idempotency_key' => 'split-test-1',
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
            'tender_type' => 'cash',
            'payments' => [
                ['tender_type' => 'cash', 'amount' => 2.00],
                ['tender_type' => 'khqr', 'amount' => 3.00],
            ],
        ])->assertStatus(201);

        $this->actingAs($admin)->getJson('/api/v1/shifts')->assertStatus(200);
        $this->actingAs($admin)->getJson("/api/v1/shifts/{$shiftId}/z-report")->assertStatus(200);

        // 2. Purchase Orders
        $sup = $this->actingAs($admin)->postJson('/api/v1/suppliers', ['name' => 'PO Supplier'])->assertStatus(201);
        $po = $this->actingAs($admin)->postJson('/api/v1/purchase-orders', [
            'outlet_id' => $outletId,
            'supplier_id' => $sup->json('data.id'),
            'items' => [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 1.25]],
        ])->assertStatus(201);
        $poId = $po->json('data.id');
        $this->actingAs($admin)->getJson("/api/v1/purchase-orders/{$poId}")->assertStatus(200);
        $this->actingAs($admin)->postJson("/api/v1/purchase-orders/{$poId}/receive")->assertStatus(200);

        // 3. Promotions & Validation
        $this->actingAs($admin)->postJson('/api/v1/promotions', [
            'name' => 'Welcome 10%',
            'code' => 'WELCOME10',
            'type' => 'percentage',
            'value' => 10,
        ])->assertStatus(201);

        $this->actingAs($admin)->postJson('/api/v1/promotions/validate', [
            'code' => 'WELCOME10',
            'subtotal' => 20,
        ])->assertStatus(200)->assertJsonPath('data.discount_amount', 2);

        // 4. Expenses & Financial Report
        $this->actingAs($admin)->postJson('/api/v1/expenses', [
            'outlet_id' => $outletId,
            'category' => 'Utilities',
            'title' => 'Electricity',
            'amount' => 25.00,
            'expense_date' => now()->toDateString(),
        ])->assertStatus(201);

        $this->actingAs($admin)->getJson('/api/v1/reports/financial')->assertStatus(200);

        // 5. Settings, Audit Logs & Customer Pickup Orders
        $this->actingAs($admin)->getJson('/api/v1/settings')
            ->assertStatus(200)
            ->assertJsonPath('data.language', 'en')
            ->assertJsonPath('data.background_color', 'default');

        $this->actingAs($admin)->putJson('/api/v1/settings', [
            'tax_rate' => '10',
            'language' => 'km',
            'background_color' => '#ffffff',
        ])->assertStatus(200);

        $this->actingAs($admin)->getJson('/api/v1/settings')
            ->assertStatus(200)
            ->assertJsonPath('data.tax_rate', '10')
            ->assertJsonPath('data.language', 'km')
            ->assertJsonPath('data.background_color', '#ffffff');

        $this->actingAs($admin)->putJson('/api/v1/settings', [
            'language' => 'fr',
        ])->assertStatus(422);

        $this->actingAs($admin)->getJson('/api/v1/audit-logs')->assertStatus(200);

        $this->actingAs($admin)->postJson('/api/v1/customer/orders', [
            'outlet_id' => $outletId,
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertStatus(201);
        $this->actingAs($admin)->getJson('/api/v1/customer/orders')->assertStatus(200);
    }

    public function test_dynamic_role_permissions_can_be_updated_and_enforced(): void
    {
        $admin = User::where('email', 'superadmin@pos.com')->firstOrFail();
        $cashier = User::where('email', 'cashier@pos.com')->firstOrFail();

        // Cashier initially cannot access dashboard summary
        $this->actingAs($cashier)->getJson('/api/v1/admin/dashboard/summary')->assertStatus(403);

        // Cashier cannot update permissions
        $this->actingAs($cashier)->putJson('/api/v1/roles/permissions/cashier', [
            'capabilities' => ['sales.create', 'reports.view'],
        ])->assertStatus(403);

        // Admin reads available capabilities and grants reports.view to cashier
        $this->actingAs($admin)->getJson('/api/v1/roles/permissions')
            ->assertStatus(200)
            ->assertJsonStructure(['data', 'available_capabilities']);

        $this->actingAs($admin)->putJson('/api/v1/roles/permissions/cashier', [
            'capabilities' => ['sales.create', 'receipts.print', 'shifts.manage', 'reports.view'],
        ])->assertStatus(200);

        // Cashier can now access dashboard summary
        $this->actingAs($cashier)->getJson('/api/v1/admin/dashboard/summary')->assertStatus(200);

        // Revoking reports.view restores 403
        $this->actingAs($admin)->putJson('/api/v1/roles/permissions/cashier', [
            'capabilities' => ['sales.create', 'receipts.print', 'shifts.manage'],
        ])->assertStatus(200);

        $this->actingAs($cashier)->getJson('/api/v1/admin/dashboard/summary')->assertStatus(403);
    }

    public function test_real_world_promotions_bogo_product_category_and_events(): void
    {
        $admin = User::where('email', 'superadmin@pos.com')->firstOrFail();

        $catId = DB::table('categories')->insertGetId([
            'name' => 'Bakery',
            'slug' => 'bakery-promo-test',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $pancakeId = DB::table('products')->insertGetId([
            'category_id' => $catId,
            'name' => 'Pancake',
            'sku' => 'PAN-001',
            'selling_price' => 5.00,
            'cost_price' => 2.00,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $drinkId = DB::table('products')->insertGetId([
            'name' => 'Iced Tea',
            'sku' => 'DRK-001',
            'selling_price' => 2.50,
            'cost_price' => 0.80,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 1. Auto-apply Event 10% off Bakery category
        $this->actingAs($admin)->postJson('/api/v1/promotions', [
            'name' => 'Happy Hour Bakery',
            'type' => 'percentage',
            'scope' => 'category',
            'target_ids' => [$catId],
            'value' => 10,
            'auto_apply' => true,
            'event_name' => 'Happy Hour',
            'is_active' => true,
        ])->assertStatus(201);

        // 2. BOGO: Buy 1 Pancake, Get 1 Iced Tea Free (auto-apply)
        $this->actingAs($admin)->postJson('/api/v1/promotions', [
            'name' => 'Buy Pancake Free Drink',
            'type' => 'bogo',
            'scope' => 'product',
            'target_ids' => [$pancakeId],
            'buy_qty' => 1,
            'get_qty' => 1,
            'reward_product_id' => $drinkId,
            'value' => 100,
            'auto_apply' => true,
            'is_active' => true,
        ])->assertStatus(201);

        // Evaluate cart with 1 Pancake ($5) + 1 Iced Tea ($2.50):
        // Bakery 10% off Pancake = $0.50, Free Iced Tea = $2.50 => total $3.00 discount
        $evalRes = $this->actingAs($admin)->postJson('/api/v1/promotions/evaluate', [
            'items' => [
                ['product_id' => $pancakeId, 'quantity' => 1],
                ['product_id' => $drinkId, 'quantity' => 1],
            ],
        ])->assertStatus(200);

        $evalRes->assertJsonPath('data.discount_amount', 3);
        $this->assertCount(1, $evalRes->json('data.free_items'));
        $this->assertEquals('Iced Tea', $evalRes->json('data.free_items.0.product_name'));
    }

    public function test_dynamic_settings_persistence_and_checkout_enforcement(): void
    {
        $admin = User::where('email', 'superadmin@pos.com')->firstOrFail();
        $outletId = DB::table('outlets')->value('id');
        $registerId = DB::table('registers')->value('id');
        $product = DB::table('products')->where('sku', 'BEV-AME-01')->first();

        // 1. Update dynamic settings across groups
        $this->actingAs($admin)->putJson('/api/v1/settings', [
            'store_name' => 'Phnom Penh Coffee Roasters',
            'tax_id' => 'K001-99887766',
            'receipt_prefix' => 'INV-',
            'po_prefix' => 'PORD-',
            'require_open_shift' => '1',
            'allow_negative_stock' => '0',
            'enable_khqr' => '0',
            'low_stock_threshold' => '15',
            'expiry_alert_days' => '45',
        ])->assertStatus(200)
          ->assertJsonPath('data.store_name', 'Phnom Penh Coffee Roasters')
          ->assertJsonPath('data.receipt_prefix', 'INV-')
          ->assertJsonPath('data.allow_negative_stock', '0');

        // 2. Verify GET /settings returns persisted values
        $this->actingAs($admin)->getJson('/api/v1/settings')
            ->assertStatus(200)
            ->assertJsonPath('data.tax_id', 'K001-99887766')
            ->assertJsonPath('data.po_prefix', 'PORD-');

        // 3. Enforce require_open_shift: checkout without shift_id fails
        $this->actingAs($admin)->postJson('/api/v1/sales', [
            'outlet_id' => $outletId,
            'register_id' => $registerId,
            'idempotency_key' => 'dyn-no-shift-1',
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'tender_type' => 'cash',
        ])->assertStatus(400);

        // Open a shift
        $shiftRes = $this->actingAs($admin)->postJson('/api/v1/shifts/open', [
            'opening_float' => 50,
            'outlet_id' => $outletId,
            'register_id' => $registerId,
        ])->assertStatus(201);
        $shiftId = $shiftRes->json('data.id');

        // 4. Enforce disabled tender (enable_khqr = '0')
        $this->actingAs($admin)->postJson('/api/v1/sales', [
            'outlet_id' => $outletId,
            'register_id' => $registerId,
            'shift_id' => $shiftId,
            'idempotency_key' => 'dyn-disabled-khqr-1',
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'tender_type' => 'khqr',
        ])->assertStatus(400);

        // 5. Enforce allow_negative_stock = '0' (request 999 > 100 on_hand)
        $this->actingAs($admin)->postJson('/api/v1/sales', [
            'outlet_id' => $outletId,
            'register_id' => $registerId,
            'shift_id' => $shiftId,
            'idempotency_key' => 'dyn-neg-stock-1',
            'items' => [['product_id' => $product->id, 'quantity' => 999]],
            'tender_type' => 'cash',
        ])->assertStatus(400);

        // 6. Valid sale uses dynamic receipt_prefix ('INV-')
        $okSale = $this->actingAs($admin)->postJson('/api/v1/sales', [
            'outlet_id' => $outletId,
            'register_id' => $registerId,
            'shift_id' => $shiftId,
            'idempotency_key' => 'dyn-ok-sale-1',
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
            'tender_type' => 'cash',
        ])->assertStatus(201);

        $this->assertStringStartsWith('INV-', $okSale->json('data.sale.receipt_number'));
    }

    public function test_advanced_pos_features_end_to_end(): void
    {
        $admin = User::where('email', 'superadmin@pos.com')->firstOrFail();
        $outletId = DB::table('outlets')->value('id');
        $registerId = DB::table('registers')->value('id');
        $product = DB::table('products')->where('sku', 'BEV-AME-01')->first();

        // 1. PIN login & Biometric login
        $this->actingAs($admin)->putJson("/api/v1/users/{$admin->id}", [
            'name' => $admin->name,
            'role' => $admin->role,
            'pin_code' => '4321',
        ])->assertStatus(200);

        $this->postJson('/api/v1/auth/pin-login', ['pin_code' => '4321'])
            ->assertStatus(200)
            ->assertJsonPath('user.email', 'superadmin@pos.com');

        $this->actingAs($admin)->postJson('/api/v1/auth/biometrics/register', [
            'credential_id' => 'cred-terminal-01',
            'public_key' => 'pk_test_123',
            'device_name' => 'Register #1',
        ])->assertStatus(201);

        $this->postJson('/api/v1/auth/biometric-login', [
            'credential_id' => 'cred-terminal-01',
        ])->assertStatus(200)->assertJsonPath('user.email', 'superadmin@pos.com');

        // 2. Product Batches / Lots / Serials
        $this->actingAs($admin)->postJson('/api/v1/inventory/batches', [
            'outlet_id' => $outletId,
            'product_id' => $product->id,
            'batch_number' => 'BATCH-2026-01',
            'lot_number' => 'LOT-A9',
            'serial_number' => 'SN-0001',
            'quantity' => 50,
            'expiry_date' => now()->addMonths(6)->toDateString(),
        ])->assertStatus(201);

        $this->actingAs($admin)->getJson('/api/v1/inventory/batches?q=LOT-A9')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');

        // 3. Gift Cards issue, lookup & checkout redemption
        $gcRes = $this->actingAs($admin)->postJson('/api/v1/gift-cards', [
            'code' => 'GC-VIP-100',
            'initial_balance' => 25.00,
        ])->assertStatus(201);
        $this->assertEquals('GC-VIP-100', $gcRes->json('data.code'));

        $this->actingAs($admin)->getJson('/api/v1/gift-cards/code/GC-VIP-100')
            ->assertStatus(200)
            ->assertJsonPath('data.card.current_balance', 25);

        $gcSale = $this->actingAs($admin)->postJson('/api/v1/sales', [
            'outlet_id' => $outletId,
            'register_id' => $registerId,
            'idempotency_key' => 'gc-sale-1',
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
            'tender_type' => 'gift_card',
            'gift_card_code' => 'GC-VIP-100',
        ])->assertStatus(201);
        $saleId = $gcSale->json('data.sale.id');

        $this->actingAs($admin)->getJson('/api/v1/gift-cards/code/GC-VIP-100')
            ->assertStatus(200)
            ->assertJsonPath('data.card.current_balance', 20);

        // 4. EMV P2PE Terminal Authorize (Approved & Declined)
        $this->actingAs($admin)->postJson('/api/v1/payments/emv/authorize', [
            'outlet_id' => $outletId,
            'amount' => 12.50,
            'entry_mode' => 'contactless',
            'card_brand' => 'VISA',
            'card_last4' => '4242',
        ])->assertStatus(200)->assertJsonPath('data.status', 'approved');

        $this->actingAs($admin)->postJson('/api/v1/payments/emv/authorize', [
            'outlet_id' => $outletId,
            'amount' => 12.50,
            'simulate_decline' => true,
        ])->assertStatus(402)->assertJsonPath('data.status', 'declined');

        // 5. Offline Delta Sync & Offline Sales Queue Reconciliation
        $this->actingAs($admin)->getJson("/api/v1/inventory/sync?outlet_id={$outletId}")
            ->assertStatus(200)
            ->assertJsonStructure(['data' => ['server_time', 'products', 'categories', 'settings']]);

        $syncRes = $this->actingAs($admin)->postJson('/api/v1/sales/sync', [
            'sales' => [
                [
                    'outlet_id' => $outletId,
                    'register_id' => $registerId,
                    'idempotency_key' => 'offline-sale-001',
                    'items' => [['product_id' => $product->id, 'quantity' => 1]],
                    'tender_type' => 'cash',
                ],
                [
                    'outlet_id' => $outletId,
                    'register_id' => $registerId,
                    'idempotency_key' => 'gc-sale-1', // duplicate
                    'items' => [['product_id' => $product->id, 'quantity' => 1]],
                    'tender_type' => 'cash',
                ],
            ],
        ])->assertStatus(200);
        $this->assertCount(1, $syncRes->json('data.synced'));
        $this->assertCount(1, $syncRes->json('data.duplicates'));

        // 6. Digital Receipt Dispatch (Email & SMS) + ESC/POS Raw Print
        $this->actingAs($admin)->postJson("/api/v1/sales/{$saleId}/dispatch-receipt", [
            'channel' => 'email',
            'recipient' => 'customer@example.com',
        ])->assertStatus(200);

        $this->actingAs($admin)->postJson("/api/v1/sales/{$saleId}/dispatch-receipt", [
            'channel' => 'sms',
            'recipient' => '+85512345678',
        ])->assertStatus(200);

        $this->actingAs($admin)->postJson("/api/v1/sales/{$saleId}/print-escpos", [
            'open_drawer' => true,
        ])->assertStatus(200)
          ->assertJsonStructure(['data' => ['receipt_number', 'bytes_length', 'escpos_base64']]);

        // 7. Staff Performance Leaderboard
        $this->actingAs($admin)->getJson('/api/v1/reports/leaderboard')
            ->assertStatus(200)
            ->assertJsonPath('data.leaders.0.name', $admin->name);
    }

    public function test_custom_role_create_enforce_and_delete(): void
    {
        $admin = User::where('email', 'superadmin@pos.com')->firstOrFail();

        // Create custom role with only reports.view
        $this->actingAs($admin)->postJson('/api/v1/roles', [
            'key' => 'store_auditor',
            'name' => 'Store Auditor',
            'capabilities' => ['reports.view'],
        ])->assertStatus(201)
          ->assertJsonPath('data.store_auditor.name', 'Store Auditor');

        // Assign a new user to the custom role
        $userRes = $this->actingAs($admin)->postJson('/api/v1/users', [
            'name' => 'Auditor Alice',
            'email' => 'auditor@pos.com',
            'password' => 'password123',
            'role' => 'store_auditor',
        ])->assertStatus(201);
        $auditor = User::findOrFail($userRes->json('data.id'));

        // Custom role can access financial reports, but cannot update settings
        $this->actingAs($auditor)->getJson('/api/v1/reports/financial')->assertStatus(200);
        $this->actingAs($auditor)->putJson('/api/v1/settings', ['store_name' => 'Hacked'])->assertStatus(403);

        // Cannot delete custom role while user is assigned
        $this->actingAs($admin)->deleteJson('/api/v1/roles/store_auditor')->assertStatus(400);

        // Cannot delete built-in system role
        $this->actingAs($admin)->deleteJson('/api/v1/roles/cashier')->assertStatus(400);

        // Reassign user and delete custom role
        $this->actingAs($admin)->putJson("/api/v1/users/{$auditor->id}", [
            'role' => 'cashier',
        ])->assertStatus(200);

        $this->actingAs($admin)->deleteJson('/api/v1/roles/store_auditor')->assertStatus(200);
    }

    public function test_roadmap_features_end_to_end(): void
    {
        $admin = User::where('email', 'superadmin@pos.com')->firstOrFail();
        $product = DB::table('products')->first();
        $this->assertNotNull($product);

        // #39 Training Mode — returns TRAIN- receipt without creating a DB sale
        $initialSalesCount = DB::table('sales')->count();
        $trainRes = $this->actingAs($admin)->postJson('/api/v1/sales', [
            'outlet_id' => 1,
            'register_id' => 1,
            'idempotency_key' => 'train-' . uniqid(),
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'tender_type' => 'cash',
            'training_mode' => true,
        ])->assertStatus(201);
        $this->assertStringStartsWith('TRAIN-', $trainRes->json('data.sale.receipt_number'));
        $this->assertSame($initialSalesCount, DB::table('sales')->count());

        // #38 & #40 Real checkout with discount_reason, service_charge, and gapless GDT tax_invoice_number
        $saleRes = $this->actingAs($admin)->postJson('/api/v1/sales', [
            'outlet_id' => 1,
            'register_id' => 1,
            'idempotency_key' => 'gdt-' . uniqid(),
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'tender_type' => 'cash',
            'discount_total' => 0.50,
            'discount_reason' => 'VIP customer',
            'service_charge' => 0.25,
            'order_type' => 'dine_in',
        ])->assertStatus(201);
        $this->assertStringStartsWith('INV-', (string) $saleRes->json('data.sale.tax_invoice_number'));

        // #38 Reason-code analytics
        $this->actingAs($admin)->getJson('/api/v1/reports/reason-codes')
            ->assertStatus(200)
            ->assertJsonStructure(['data' => ['discount_reasons', 'void_refund_reasons', 'by_staff']]);

        // #39 Customer marketing consent
        $custRes = $this->actingAs($admin)->postJson('/api/v1/customers', [
            'name' => 'Consent Customer',
            'email' => 'consent@example.com',
            'marketing_consent' => true,
        ])->assertStatus(201);
        $this->assertNotNull($custRes->json('data.id'));

        // #40 POS tile layout save & fetch
        $this->actingAs($admin)->putJson('/api/v1/pos/tile-layout', [
            'product_ids' => [$product->id],
        ])->assertStatus(200);
        $this->actingAs($admin)->getJson('/api/v1/pos/tile-layout')
            ->assertStatus(200)
            ->assertJsonPath('data.product_ids.0', $product->id);

        // #36 Restaurant tables, modifiers & KDS
        $t1 = $this->actingAs($admin)->postJson('/api/v1/restaurant/tables', [
            'name' => 'T-01',
            'zone' => 'Patio',
            'seats' => 4,
        ])->assertStatus(201)->json('data.id');
        $t2 = $this->actingAs($admin)->postJson('/api/v1/restaurant/tables', [
            'name' => 'T-02',
            'zone' => 'Patio',
            'seats' => 4,
        ])->assertStatus(201)->json('data.id');
        $this->actingAs($admin)->patchJson("/api/v1/restaurant/tables/{$t1}/status", ['status' => 'occupied'])->assertStatus(200);
        $kdsId = $this->actingAs($admin)->postJson('/api/v1/kds/orders', [
            'table_id' => $t1,
            'order_type' => 'dine_in',
            'items' => [['name' => 'Iced Latte', 'quantity' => 2]],
        ])->assertStatus(201)->json('data.id');
        $this->actingAs($admin)->postJson("/api/v1/restaurant/tables/{$t1}/transfer", ['target_table_id' => $t2])->assertStatus(200);
        $this->actingAs($admin)->patchJson("/api/v1/kds/orders/{$kdsId}/status", ['status' => 'preparing'])->assertStatus(200);
        $this->actingAs($admin)->getJson('/api/v1/kds/orders')->assertStatus(200);
        $modId = $this->actingAs($admin)->postJson('/api/v1/restaurant/modifiers', [
            'group_name' => 'Sugar',
            'name' => 'Less Sugar',
            'price_delta' => 0,
        ])->assertStatus(201)->json('data.id');
        $this->actingAs($admin)->deleteJson("/api/v1/restaurant/modifiers/{$modId}")->assertStatus(200);

        // #37 Franchise & tenant modules
        $this->actingAs($admin)->putJson('/api/v1/tenant/modules', [
            'tenant_plan' => 'enterprise',
            'franchise_royalty_pct' => 6,
        ])->assertStatus(200);
        $this->actingAs($admin)->getJson('/api/v1/franchise/royalties')
            ->assertStatus(200)
            ->assertJsonPath('data.royalty_pct', 6);

        // #41 Remote QR override & ERP GL export
        $token = $this->actingAs($admin)->postJson('/api/v1/auth/override-requests', [
            'action' => 'discount_override',
            'reason' => 'VIP 20%',
        ])->assertStatus(201)->json('data.token');
        $this->actingAs($admin)->postJson("/api/v1/auth/override-requests/{$token}/approve", ['decision' => 'approved'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'approved');
        $this->actingAs($admin)->postJson('/api/v1/integrations/erp/export-gl', [
            'provider' => 'quickbooks',
        ])->assertStatus(200)->assertJsonStructure(['data' => ['entries']]);

        // #42 E-Commerce sync & logs
        $this->actingAs($admin)->postJson('/api/v1/integrations/ecommerce/sync', [
            'provider' => 'shopify',
            'store_url' => 'https://demo.myshopify.com',
        ])->assertStatus(200);
        $this->actingAs($admin)->getJson('/api/v1/integrations/logs')
            ->assertStatus(200);
    }

    public function test_minio_only_dynamic_image_upload_enforcement_and_cleanup(): void
    {
        \Illuminate\Support\Facades\Storage::fake('minio');
        $admin = User::where('email', 'superadmin@pos.com')->firstOrFail();

        // 1. Upload valid image to MinIO (products folder)
        $file = \Illuminate\Http\UploadedFile::fake()->create('coffee.png', 100, 'image/png');
        $uploadRes = $this->actingAs($admin)->post('/api/v1/uploads/image', [
            'file' => $file,
            'folder' => 'products',
        ], ['Accept' => 'application/json'])->assertStatus(201);

        $minioUrl = $uploadRes->json('data.url');
        $minioKey = $uploadRes->json('data.key');
        $this->assertStringStartsWith(\App\Services\MinioMediaService::publicBaseUrl() . '/products/', $minioUrl);
        \Illuminate\Support\Facades\Storage::disk('minio')->assertExists($minioKey);

        // 2. External non-MinIO URLs must be rejected (422) on products, brands, and settings
        $this->actingAs($admin)->postJson('/api/v1/products', [
            'name' => 'External URL Product',
            'sku' => 'EXT-001',
            'selling_price' => 5,
            'image_url' => 'https://example.com/external.png',
        ])->assertStatus(422);

        $this->actingAs($admin)->postJson('/api/v1/brands', [
            'name' => 'External Brand',
            'logo' => 'https://example.com/logo.png',
        ])->assertStatus(422);

        $this->actingAs($admin)->putJson('/api/v1/settings', [
            'store_logo_url' => 'https://example.com/bad-logo.png',
        ])->assertStatus(422);

        $this->actingAs($admin)->putJson('/api/v1/settings', [
            'khqr_qr_image_url' => 'https://example.com/bad-qr.png',
        ])->assertStatus(422);

        // 3. Default static app logo (/logo/edc.svg) is allowed for store_logo_url
        $this->actingAs($admin)->putJson('/api/v1/settings', [
            'store_logo_url' => '/logo/edc.svg',
        ])->assertStatus(200);

        // 4. MinIO URL is accepted for product creation and cleaned up when replaced
        $prodRes = $this->actingAs($admin)->postJson('/api/v1/products', [
            'name' => 'MinIO Coffee',
            'sku' => 'MINIO-001',
            'selling_price' => 4.5,
            'image_url' => $minioUrl,
        ])->assertStatus(201);

        $prodId = $prodRes->json('data.id');
        $this->actingAs($admin)->putJson("/api/v1/products/{$prodId}", [
            'image_url' => null,
        ])->assertStatus(200);

        \Illuminate\Support\Facades\Storage::disk('minio')->assertMissing($minioKey);

        // 5. Any authenticated role (including cashier) can CRUD their own profile avatar in MinIO
        $cashier = User::where('email', 'cashier@pos.com')->firstOrFail();
        $avatarFile = \Illuminate\Http\UploadedFile::fake()->create('me.png', 80, 'image/png');
        $avatarRes = $this->actingAs($cashier)->post('/api/v1/me/avatar', [
            'file' => $avatarFile,
        ], ['Accept' => 'application/json'])->assertStatus(201);

        $avatarKey = $avatarRes->json('data.key');
        $avatarUrl = $avatarRes->json('data.avatar_url');
        \Illuminate\Support\Facades\Storage::disk('minio')->assertExists($avatarKey);
        $this->actingAs($cashier)->getJson('/api/v1/me')
            ->assertStatus(200)
            ->assertJsonPath('user.avatar_url', $avatarUrl);

        // Delete own profile avatar cleans up MinIO and clears users.avatar_url
        $this->actingAs($cashier)->deleteJson('/api/v1/me/avatar')
            ->assertStatus(200)
            ->assertJsonPath('data.avatar_url', null);
        \Illuminate\Support\Facades\Storage::disk('minio')->assertMissing($avatarKey);
    }

    public function test_security_hardening_lockout_password_policy_sessions_and_headers(): void
    {
        $admin = User::where('email', 'superadmin@pos.com')->firstOrFail();

        // 1. Security HTTP headers present on API responses
        $res = $this->actingAs($admin)->getJson('/api/v1/settings')->assertStatus(200);
        $res->assertHeader('X-Content-Type-Options', 'nosniff');
        $res->assertHeader('X-Frame-Options', 'DENY');

        // 2. Configure strict security settings (2 max login attempts, min length 8 + uppercase & number)
        $this->actingAs($admin)->putJson('/api/v1/settings', [
            'security_max_login_attempts' => 2,
            'security_lockout_minutes' => 10,
            'security_password_min_length' => 8,
            'security_password_require_mixed' => '1',
        ])->assertStatus(200);

        // 3. Password policy rejects weak password on user creation
        $this->actingAs($admin)->postJson('/api/v1/users', [
            'name' => 'Weak Pass User',
            'email' => 'weak@pos.com',
            'password' => 'weakpass',
            'role' => 'cashier',
        ])->assertStatus(422);

        // Strong password passes
        $this->actingAs($admin)->postJson('/api/v1/users', [
            'name' => 'Strong Pass User',
            'email' => 'strong@pos.com',
            'password' => 'StrongPass9',
            'role' => 'cashier',
        ])->assertStatus(201);

        // 4. Brute-force lockout after 2 failed logins
        $this->postJson('/api/v1/auth/login', ['email' => 'strong@pos.com', 'password' => 'Wrong123'])->assertStatus(422);
        $this->postJson('/api/v1/auth/login', ['email' => 'strong@pos.com', 'password' => 'Wrong123'])->assertStatus(422);
        $this->postJson('/api/v1/auth/login', ['email' => 'strong@pos.com', 'password' => 'Wrong123'])->assertStatus(429);

        // 5. Active sessions list, revoke, and security alerts
        $loginA = $this->postJson('/api/v1/auth/login', ['email' => 'superadmin@pos.com', 'password' => 'password'])->assertStatus(200);
        $tokenA = $loginA->json('token');

        $sessRes = $this->withToken($tokenA)->getJson('/api/v1/security/sessions?scope=all')->assertStatus(200);
        $this->assertNotEmpty($sessRes->json('data'));

        $this->withToken($tokenA)->getJson('/api/v1/security/alerts')->assertStatus(200);

        $firstSessionId = $sessRes->json('data.0.id');
        $this->withToken($tokenA)->deleteJson("/api/v1/security/sessions/{$firstSessionId}")->assertStatus(200);
    }
}
