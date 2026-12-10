<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SaleController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        $outletId = $user->role === 'super_admin'
            ? $request->query('outlet_id')
            : ($user->outlet_id ?? 1);
        $status = $request->query('status');
        $search = $request->query('q');

        $query = DB::table('sales as s')
            ->leftJoin('users as u', 's.user_id', '=', 'u.id')
            ->leftJoin('outlets as o', 's.outlet_id', '=', 'o.id')
            ->leftJoin('payments as p', 's.id', '=', 'p.sale_id');

        if (!empty($outletId)) {
            $query->where('s.outlet_id', $outletId);
        }
        if (!empty($status)) {
            $query->where('s.status', $status);
        }
        if (!empty($search)) {
            $query->where('s.receipt_number', 'like', "%{$search}%");
        }

        $sales = $query->select(
            's.id',
            's.receipt_number',
            's.outlet_id',
            'o.name as outlet_name',
            's.user_id',
            'u.name as cashier_name',
            's.subtotal',
            's.tax_total',
            's.discount_total',
            's.grand_total',
            's.currency',
            's.status',
            'p.tender_type',
            's.created_at'
        )
            ->orderByDesc('s.id')
            ->limit(100)
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $sales,
        ]);
    }

    public function show($id)
    {
        $sale = DB::table('sales as s')
            ->leftJoin('users as u', 's.user_id', '=', 'u.id')
            ->leftJoin('payments as p', 's.id', '=', 'p.sale_id')
            ->where('s.id', $id)
            ->select('s.*', 'u.name as cashier_name', 'p.tender_type', 'p.status as payment_status')
            ->first();

        if (!$sale) {
            return response()->json(['status' => 'error', 'message' => 'Sale not found.'], 404);
        }

        $lines = DB::table('sale_lines')->where('sale_id', $id)->get();
        $refunds = DB::table('refunds')->where('sale_id', $id)->get();

        return response()->json([
            'status' => 'success',
            'data' => [
                'sale' => $sale,
                'lines' => $lines,
                'refunds' => $refunds,
            ],
        ]);
    }

    public function refund(Request $request, $id)
    {
        $validated = $request->validate([
            'reason' => 'required|string|max:255',
            'amount' => 'nullable|numeric|min:0.01',
        ]);

        return DB::transaction(function () use ($request, $id, $validated) {
            $sale = DB::table('sales')->where('id', $id)->lockForUpdate()->first();
            if (!$sale) {
                return response()->json(['status' => 'error', 'message' => 'Sale not found.'], 404);
            }
            if ($sale->status !== 'completed') {
                return response()->json([
                    'status' => 'error',
                    'message' => "Only completed sales can be refunded (current status: {$sale->status}).",
                ], 422);
            }

            $payment = DB::table('payments')->where('sale_id', $sale->id)->first();
            if (!$payment) {
                return response()->json(['status' => 'error', 'message' => 'Payment record not found.'], 422);
            }

            $refundAmount = $validated['amount'] ?? (float) $sale->grand_total;
            if ($refundAmount > (float) $sale->grand_total) {
                return response()->json(['status' => 'error', 'message' => 'Refund amount cannot exceed grand total.'], 422);
            }

            DB::table('refunds')->insert([
                'sale_id' => $sale->id,
                'payment_id' => $payment->id,
                'user_id' => $request->user()->id,
                'amount' => $refundAmount,
                'reason' => $validated['reason'],
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('sales')->where('id', $sale->id)->update([
                'status' => 'refunded',
                'updated_at' => now(),
            ]);

            DB::table('payments')->where('id', $payment->id)->update([
                'status' => 'refunded',
                'updated_at' => now(),
            ]);

            $this->restoreInventoryForSale($sale, $request->user()->id, 'return');

            return response()->json([
                'status' => 'success',
                'message' => 'Sale refunded and inventory restored.',
            ]);
        });
    }

    public function void(Request $request, $id)
    {
        $validated = $request->validate([
            'reason' => 'required|string|max:255',
        ]);

        return DB::transaction(function () use ($request, $id, $validated) {
            $sale = DB::table('sales')->where('id', $id)->lockForUpdate()->first();
            if (!$sale) {
                return response()->json(['status' => 'error', 'message' => 'Sale not found.'], 404);
            }
            if ($sale->status !== 'completed') {
                return response()->json([
                    'status' => 'error',
                    'message' => "Only completed sales can be voided (current status: {$sale->status}).",
                ], 422);
            }

            DB::table('sales')->where('id', $sale->id)->update([
                'status' => 'cancelled',
                'updated_at' => now(),
            ]);

            DB::table('payments')->where('sale_id', $sale->id)->update([
                'status' => 'failed',
                'updated_at' => now(),
            ]);

            $this->restoreInventoryForSale($sale, $request->user()->id, 'return');

            DB::table('audit_logs')->insert([
                'user_id' => $request->user()->id,
                'outlet_id' => $sale->outlet_id,
                'action' => 'sale.voided',
                'auditable_type' => 'Sale',
                'auditable_id' => $sale->id,
                'new_values' => json_encode(['reason' => $validated['reason']]),
                'ip_address' => $request->ip(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return response()->json([
                'status' => 'success',
                'message' => 'Sale voided and inventory restored.',
            ]);
        });
    }

    private function restoreInventoryForSale(object $sale, int $userId, string $movementType): void
    {
        $lines = DB::table('sale_lines')->where('sale_id', $sale->id)->get();
        foreach ($lines as $line) {
            $balance = DB::table('inventory_balances')
                ->where('outlet_id', $sale->outlet_id)
                ->where('product_id', $line->product_id)
                ->lockForUpdate()
                ->first();

            $restoreQty = $line->quantity * max(1, (int) ($line->unit_multiplier ?? 1));

            if ($balance) {
                $newOnHand = $balance->on_hand + $restoreQty;
                DB::table('inventory_balances')->where('id', $balance->id)->update([
                    'on_hand' => $newOnHand,
                    'available' => $newOnHand - $balance->reserved,
                    'updated_at' => now(),
                ]);
            }

            DB::table('inventory_movements')->insert([
                'outlet_id' => $sale->outlet_id,
                'product_id' => $line->product_id,
                'variant_id' => $line->variant_id,
                'quantity_change' => $restoreQty,
                'movement_type' => $movementType,
                'reference_type' => 'Sale',
                'reference_id' => $sale->id,
                'created_by' => $userId,
                'notes' => "Restored from {$sale->receipt_number}" . (!empty($line->unit_name) ? " ({$line->quantity} × {$line->unit_name})" : ''),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }
}
