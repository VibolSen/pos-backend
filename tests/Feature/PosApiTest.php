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
}
