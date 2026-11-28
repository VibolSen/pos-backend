<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Exception;

class CheckoutService
{
    public function finalizeSale(array $data, User $cashier): array
    {
        return DB::transaction(function () use ($data, $cashier) {
            // 1. Idempotency Check
            $existingSale = DB::table('sales')->where('idempotency_key', $data['idempotency_key'])->first();
            if ($existingSale) {
                $lines = DB::table('sale_lines')->where('sale_id', $existingSale->id)->get();
                return [
                    'sale' => $existingSale,
                    'lines' => $lines,
                    'is_duplicate' => true,
                ];
            }

            // 2. Server-side totals calculation
            $subtotal = 0;
            $saleLines = [];

            foreach ($data['items'] as $item) {
                $product = DB::table('products')->where('id', $item['product_id'])->where('is_active', true)->first();
                if (!$product) {
                    throw new Exception("Product ID {$item['product_id']} not found or inactive.");
                }

                $lineSubtotal = $product->selling_price * $item['quantity'];
                $subtotal += $lineSubtotal;

                $saleLines[] = [
                    'product_id' => $product->id,
                    'variant_id' => $item['variant_id'] ?? null,
                    'product_name' => $product->name,
                    'unit_price' => $product->selling_price,
                    'quantity' => $item['quantity'],
                    'discount_amount' => 0,
                    'subtotal' => $lineSubtotal,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }

            $settings = DB::table('settings')->pluck('value', 'key');
            $redeemRate = (float) ($settings['loyalty_redeem_rate'] ?? 0.05);
            $earnRate = (float) ($settings['loyalty_earn_rate'] ?? 1);

            $discountTotal = (float) ($data['discount_total'] ?? 0);
            $customerId = isset($data['customer_id']) ? (int) $data['customer_id'] : null;
            $redeemPoints = (int) ($data['redeem_points'] ?? 0);

            if ($customerId && $redeemPoints > 0) {
                $customer = DB::table('customers')->where('id', $customerId)->lockForUpdate()->first();
                if (!$customer || $customer->loyalty_points < $redeemPoints) {
                    throw new Exception('Insufficient loyalty points.');
                }
                $pointsDiscount = round($redeemPoints * $redeemRate, 2);
                $discountTotal = min($subtotal, $discountTotal + $pointsDiscount);
                DB::table('customers')->where('id', $customerId)->update([
                    'loyalty_points' => $customer->loyalty_points - $redeemPoints,
                    'updated_at' => now(),
                ]);
            }

            if ($discountTotal > $subtotal) {
                throw new Exception('Discount cannot exceed subtotal.');
            }
            $taxTotal = (float) ($data['tax_total'] ?? 0);
            $grandTotal = ($subtotal - $discountTotal) + $taxTotal;

            // 3. Create Immutable Sale Header
            $receiptNumber = 'REC-' . date('Ymd') . '-' . strtoupper(substr(uniqid(), -5));

            $saleId = DB::table('sales')->insertGetId([
                'outlet_id' => $data['outlet_id'],
                'register_id' => $data['register_id'],
                'shift_id' => $data['shift_id'] ?? null,
                'user_id' => $cashier->id,
                'receipt_number' => $receiptNumber,
                'idempotency_key' => $data['idempotency_key'],
                'subtotal' => $subtotal,
                'tax_total' => $taxTotal,
                'discount_total' => $discountTotal,
                'grand_total' => $grandTotal,
                'currency' => $data['currency'] ?? 'USD',
                'status' => 'completed',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            // 4. Attach Sale Lines & Append Inventory Ledger
            foreach ($saleLines as &$line) {
                $line['sale_id'] = $saleId;
                DB::table('sale_lines')->insert($line);

                // Lock and deduct stock from balance
                $balance = DB::table('inventory_balances')
                    ->where('outlet_id', $data['outlet_id'])
                    ->where('product_id', $line['product_id'])
                    ->lockForUpdate()
                    ->first();

                if ($balance) {
                    $newOnHand = $balance->on_hand - $line['quantity'];
                    DB::table('inventory_balances')
                        ->where('id', $balance->id)
                        ->update([
                            'on_hand' => $newOnHand,
                            'available' => $newOnHand - $balance->reserved,
                            'updated_at' => now(),
                        ]);
                }

                // Record append-only movement
                DB::table('inventory_movements')->insert([
                    'outlet_id' => $data['outlet_id'],
                    'product_id' => $line['product_id'],
                    'variant_id' => $line['variant_id'],
                    'quantity_change' => -$line['quantity'],
                    'movement_type' => 'sale',
                    'reference_type' => 'Sale',
                    'reference_id' => $saleId,
                    'created_by' => $cashier->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            // 5. Record Payment(s) (supports single or split tender)
            $splitPayments = $data['payments'] ?? null;
            $recordedPayments = [];

            if (is_array($splitPayments) && count($splitPayments) > 0) {
                $paidSum = 0.0;
                foreach ($splitPayments as $sp) {
                    $paidSum += (float) $sp['amount'];
                }
                if ($paidSum + 0.01 < $grandTotal) {
                    throw new Exception('Split payment total is less than grand total.');
                }
                foreach ($splitPayments as $sp) {
                    $pid = DB::table('payments')->insertGetId([
                        'sale_id' => $saleId,
                        'tender_type' => $sp['tender_type'],
                        'amount' => (float) $sp['amount'],
                        'currency' => $data['currency'] ?? 'USD',
                        'status' => 'paid',
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                    $recordedPayments[] = $pid;
                }
                $paymentId = $recordedPayments[0];
            } else {
                $paymentId = DB::table('payments')->insertGetId([
                    'sale_id' => $saleId,
                    'tender_type' => $data['tender_type'] ?? 'cash',
                    'amount' => $grandTotal,
                    'currency' => $data['currency'] ?? 'USD',
                    'status' => 'paid',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            if ($customerId) {
                $earnedPoints = (int) floor($grandTotal * $earnRate);
                DB::table('customers')->where('id', $customerId)->increment('loyalty_points', $earnedPoints);
                DB::table('customers')->where('id', $customerId)->increment('total_spent', $grandTotal);
            }

            $sale = DB::table('sales')->where('id', $saleId)->first();

            return [
                'sale' => $sale,
                'lines' => $saleLines,
                'is_duplicate' => false,
            ];
        });
    }
}
