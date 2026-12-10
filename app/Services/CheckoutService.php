<?php

namespace App\Services;

use App\Http\Controllers\Api\V1\SettingsController;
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

            $settings = SettingsController::allSettings();

            // 1b. Enforce Require Open Shift
            if (($settings['require_open_shift'] ?? '0') === '1' && empty($data['shift_id'])) {
                throw new Exception('An open shift is required before processing sales.');
            }

            // 1c. Enforce Enabled Payment Methods
            $splitPayments = $data['payments'] ?? null;
            if (is_array($splitPayments) && count($splitPayments) > 0) {
                if (($settings['enable_split_payment'] ?? '1') !== '1') {
                    throw new Exception('Split payments are currently disabled in system settings.');
                }
                foreach ($splitPayments as $sp) {
                    $t = $sp['tender_type'] ?? 'cash';
                    if (in_array($t, ['cash', 'khqr', 'aba_payway'], true) && ($settings["enable_{$t}"] ?? '1') !== '1') {
                        throw new Exception("Payment method '{$t}' is currently disabled.");
                    }
                }
            } else {
                $t = $data['tender_type'] ?? 'cash';
                if (in_array($t, ['cash', 'khqr', 'aba_payway'], true) && ($settings["enable_{$t}"] ?? '1') !== '1') {
                    throw new Exception("Payment method '{$t}' is currently disabled.");
                }
            }

            // 2. Server-side totals calculation
            $subtotal = 0;
            $saleLines = [];

            foreach ($data['items'] as $item) {
                $product = DB::table('products')->where('id', $item['product_id'])->where('is_active', true)->first();
                if (!$product) {
                    throw new Exception("Product ID {$item['product_id']} not found or inactive.");
                }

                $unitPrice = (float) $product->selling_price;
                $unitId = null;
                $unitName = null;
                $unitMultiplier = 1;

                if (!empty($item['unit_id']) && DB::getSchemaBuilder()->hasTable('product_units')) {
                    $unit = DB::table('product_units')
                        ->where('id', (int) $item['unit_id'])
                        ->where('product_id', $product->id)
                        ->where('is_active', true)
                        ->first();
                    if (!$unit) {
                        throw new Exception("Invalid unit selected for {$product->name}.");
                    }
                    $unitPrice = (float) $unit->selling_price;
                    $unitId = (int) $unit->id;
                    $unitName = (string) $unit->unit_name;
                    $unitMultiplier = max(1, (int) $unit->conversion_factor);
                }

                $lineSubtotal = round($unitPrice * $item['quantity'], 2);
                $subtotal += $lineSubtotal;

                $saleLines[] = [
                    'product_id' => $product->id,
                    'variant_id' => $item['variant_id'] ?? null,
                    'product_unit_id' => $unitId,
                    'unit_name' => $unitName,
                    'unit_multiplier' => $unitMultiplier,
                    'product_name' => $unitName ? "{$product->name} ({$unitName})" : $product->name,
                    'unit_price' => $unitPrice,
                    'quantity' => $item['quantity'],
                    'discount_amount' => 0,
                    'subtotal' => $lineSubtotal,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }

            $loyaltyEnabled = ($settings['loyalty_enabled'] ?? '1') === '1';
            $redeemRate = (float) ($settings['loyalty_redeem_rate'] ?? 0.05);
            $earnRate = (float) ($settings['loyalty_earn_rate'] ?? 1);
            $minRedeemPoints = (int) ($settings['loyalty_min_redeem_points'] ?? 0);
            $maxRedeemPct = (float) ($settings['loyalty_max_redeem_pct'] ?? 100);
            $allowNegativeStock = ($settings['allow_negative_stock'] ?? '1') === '1';
            $taxMode = $settings['tax_mode'] ?? 'exclusive';

            $discountTotal = (float) ($data['discount_total'] ?? 0);
            $customerId = isset($data['customer_id']) ? (int) $data['customer_id'] : null;
            $redeemPoints = (int) ($data['redeem_points'] ?? 0);

            if ($customerId && $redeemPoints > 0) {
                if (!$loyaltyEnabled) {
                    throw new Exception('Loyalty program is currently disabled.');
                }
                if ($redeemPoints < $minRedeemPoints) {
                    throw new Exception("Minimum {$minRedeemPoints} loyalty points required to redeem.");
                }
                $customer = DB::table('customers')->where('id', $customerId)->lockForUpdate()->first();
                if (!$customer || $customer->loyalty_points < $redeemPoints) {
                    throw new Exception('Insufficient loyalty points.');
                }
                $pointsDiscount = round($redeemPoints * $redeemRate, 2);
                $maxAllowedPointsDiscount = round($subtotal * ($maxRedeemPct / 100), 2);
                if ($pointsDiscount > $maxAllowedPointsDiscount + 0.01) {
                    throw new Exception("Loyalty redemption cannot exceed {$maxRedeemPct}% of the order subtotal.");
                }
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
            $serviceCharge = round((float) ($data['service_charge'] ?? 0), 2);
            $grandTotal = $taxMode === 'inclusive'
                ? max(0, $subtotal - $discountTotal + $serviceCharge)
                : ($subtotal - $discountTotal) + $taxTotal + $serviceCharge;

            // Practice / Training Mode: return simulated receipt without mutating real stock or ledger
            if (!empty($data['training_mode'])) {
                $trainReceipt = 'TRAIN-' . date('Ymd') . '-' . strtoupper(substr(uniqid(), -5));
                return [
                    'sale' => (object) [
                        'id' => 0,
                        'outlet_id' => $data['outlet_id'],
                        'receipt_number' => $trainReceipt,
                        'tax_invoice_number' => 'TRAINING-ONLY',
                        'subtotal' => $subtotal,
                        'tax_total' => $taxTotal,
                        'service_charge' => $serviceCharge,
                        'discount_total' => $discountTotal,
                        'grand_total' => $grandTotal,
                        'currency' => $data['currency'] ?? 'USD',
                        'status' => 'training',
                        'order_type' => $data['order_type'] ?? 'takeaway',
                        'created_at' => now()->toDateTimeString(),
                    ],
                    'lines' => $saleLines,
                    'payments' => [
                        ['tender_type' => $data['tender_type'] ?? 'cash', 'amount' => $grandTotal, 'status' => 'training'],
                    ],
                    'is_duplicate' => false,
                    'is_training' => true,
                ];
            }

            // 3. Create Immutable Sale Header + Gapless Sequential GDT Tax Invoice Number
            $receiptPrefix = trim((string) ($settings['receipt_prefix'] ?? 'REC-'));
            if ($receiptPrefix === '') {
                $receiptPrefix = 'REC-';
            }
            $receiptNumber = $receiptPrefix . date('Ymd') . '-' . strtoupper(substr(uniqid(), -5));

            $taxInvoiceNumber = null;
            if (DB::getSchemaBuilder()->hasTable('invoice_sequences')) {
                $year = (int) date('Y');
                $seq = DB::table('invoice_sequences')
                    ->where('outlet_id', $data['outlet_id'])
                    ->where('year', $year)
                    ->lockForUpdate()
                    ->first();
                if ($seq) {
                    $nextNum = (int) $seq->last_number + 1;
                    DB::table('invoice_sequences')->where('id', $seq->id)->update([
                        'last_number' => $nextNum,
                        'updated_at' => now(),
                    ]);
                } else {
                    $nextNum = 1;
                    DB::table('invoice_sequences')->insert([
                        'outlet_id' => $data['outlet_id'],
                        'year' => $year,
                        'last_number' => $nextNum,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
                $taxInvoiceNumber = sprintf('INV-%d-%02d-%06d', $year, (int) $data['outlet_id'], $nextNum);
            }

            $saleInsert = [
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
            ];
            if (DB::getSchemaBuilder()->hasColumn('sales', 'tax_invoice_number')) {
                $saleInsert['tax_invoice_number'] = $taxInvoiceNumber;
                $saleInsert['discount_reason'] = $data['discount_reason'] ?? null;
                $saleInsert['order_type'] = $data['order_type'] ?? 'takeaway';
                $saleInsert['table_id'] = !empty($data['table_id']) ? (int) $data['table_id'] : null;
                $saleInsert['service_charge'] = $serviceCharge;
            }
            $saleId = DB::table('sales')->insertGetId($saleInsert);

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

                $baseQtyToDeduct = $line['quantity'] * max(1, (int) ($line['unit_multiplier'] ?? 1));

                if ($balance) {
                    if (!$allowNegativeStock && $balance->on_hand < $baseQtyToDeduct) {
                        throw new Exception("Insufficient stock for {$line['product_name']} (available: {$balance->on_hand} base units, needed: {$baseQtyToDeduct}).");
                    }
                    $newOnHand = $balance->on_hand - $baseQtyToDeduct;
                    DB::table('inventory_balances')
                        ->where('id', $balance->id)
                        ->update([
                            'on_hand' => $newOnHand,
                            'available' => $newOnHand - $balance->reserved,
                            'updated_at' => now(),
                        ]);
                } elseif (!$allowNegativeStock) {
                    throw new Exception("Insufficient stock for {$line['product_name']} (available: 0).");
                }

                // Record append-only movement
                DB::table('inventory_movements')->insert([
                    'outlet_id' => $data['outlet_id'],
                    'product_id' => $line['product_id'],
                    'variant_id' => $line['variant_id'],
                    'quantity_change' => -$baseQtyToDeduct,
                    'movement_type' => 'sale',
                    'reference_type' => 'Sale',
                    'reference_id' => $saleId,
                    'created_by' => $cashier->id,
                    'notes' => !empty($line['unit_name']) ? "Sold {$line['quantity']} × {$line['unit_name']} ({$baseQtyToDeduct} base units)" : null,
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

            // 5b. Deduct Gift Card balance if gift_card tender used
            $giftCardCode = isset($data['gift_card_code']) ? strtoupper(trim((string) $data['gift_card_code'])) : '';
            $giftCardAmount = 0.0;
            if (is_array($splitPayments) && count($splitPayments) > 0) {
                foreach ($splitPayments as $sp) {
                    if (($sp['tender_type'] ?? '') === 'gift_card') {
                        $giftCardAmount += (float) $sp['amount'];
                    }
                }
            } elseif (($data['tender_type'] ?? '') === 'gift_card') {
                $giftCardAmount = $grandTotal;
            }

            if ($giftCardAmount > 0) {
                if ($giftCardCode === '') {
                    throw new Exception('Gift card code is required for gift card payments.');
                }
                $card = DB::table('gift_cards')->where('code', $giftCardCode)->lockForUpdate()->first();
                if (!$card || $card->status !== 'active') {
                    throw new Exception('Gift card is invalid or inactive.');
                }
                if ($card->expires_at && $card->expires_at < now()->toDateString()) {
                    throw new Exception('Gift card has expired.');
                }
                if ((float) $card->current_balance + 0.001 < $giftCardAmount) {
                    throw new Exception('Insufficient gift card balance.');
                }
                $newBal = round((float) $card->current_balance - $giftCardAmount, 2);
                DB::table('gift_cards')->where('id', $card->id)->update([
                    'current_balance' => $newBal,
                    'status' => $newBal <= 0 ? 'depleted' : 'active',
                    'updated_at' => now(),
                ]);
                DB::table('gift_card_transactions')->insert([
                    'gift_card_id' => $card->id,
                    'sale_id' => $saleId,
                    'type' => 'redeem',
                    'amount' => -$giftCardAmount,
                    'balance_after' => $newBal,
                    'user_id' => $cashier->id,
                    'notes' => "POS Checkout {$receiptNumber}",
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            if ($customerId) {
                if ($loyaltyEnabled && $earnRate > 0) {
                    $earnedPoints = (int) floor($grandTotal * $earnRate);
                    if ($earnedPoints > 0) {
                        DB::table('customers')->where('id', $customerId)->increment('loyalty_points', $earnedPoints);
                    }
                }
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
