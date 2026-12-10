<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class InventoryController extends Controller
{
    private function resolveOutletId(Request $request, ?int $requested = null): int
    {
        $user = $request->user();
        if ($user && $user->role !== 'super_admin' && $user->outlet_id) {
            return (int) $user->outlet_id;
        }
        return (int) ($requested ?? $request->query('outlet_id', $user?->outlet_id ?? 1));
    }

    public function balances(Request $request)
    {
        $outletId = $this->resolveOutletId($request);
        $status = $request->query('status');
        $search = $request->query('q');
        $settings = SettingsController::allSettings();
        $defaultLowStock = (int) ($settings['low_stock_threshold'] ?? 10);

        $query = DB::table('inventory_balances as ib')
            ->join('products as p', 'ib.product_id', '=', 'p.id')
            ->leftJoin('categories as c', 'p.category_id', '=', 'c.id')
            ->join('outlets as o', 'ib.outlet_id', '=', 'o.id')
            ->where('ib.outlet_id', $outletId);

        if (!empty($search)) {
            $query->where(function ($q) use ($search) {
                $q->where('p.name', 'like', "%{$search}%")
                  ->orWhere('p.sku', 'like', "%{$search}%")
                  ->orWhere('p.barcode', 'like', "%{$search}%");
            });
        }

        if ($status === 'low_stock') {
            $query->whereRaw('ib.on_hand <= COALESCE(NULLIF(p.min_reorder_point, 0), ?)', [$defaultLowStock]);
        } elseif ($status === 'out_of_stock') {
            $query->where('ib.on_hand', '<=', 0);
        } elseif ($status === 'in_stock') {
            $query->where('ib.on_hand', '>', 0);
        }

        $balances = $query->select(
                'ib.id as balance_id',
                'ib.outlet_id',
                'o.name as outlet_name',
                'p.id as product_id',
                'p.name as product_name',
                'p.sku',
                'p.barcode',
                'p.selling_price as price',
                'p.cost_price',
                'p.image_url as image',
                'p.min_reorder_point',
                'c.name as category_name',
                'ib.on_hand',
                'ib.reserved',
                DB::raw('(ib.on_hand - ib.reserved) as available'),
                DB::raw("CASE WHEN ib.on_hand <= COALESCE(NULLIF(p.min_reorder_point, 0), {$defaultLowStock}) THEN 1 ELSE 0 END as is_low_stock")
            )
            ->orderBy('p.name', 'asc')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $balances,
        ]);
    }

    public function movements(Request $request)
    {
        $outletId = $request->query('outlet_id');
        $movementType = $request->query('type');
        $search = $request->query('q');

        $query = DB::table('inventory_movements as im')
            ->join('products as p', 'im.product_id', '=', 'p.id')
            ->join('outlets as o', 'im.outlet_id', '=', 'o.id')
            ->leftJoin('users as u', 'im.created_by', '=', 'u.id');

        if (!empty($outletId)) {
            $query->where('im.outlet_id', $outletId);
        }

        if (!empty($movementType)) {
            $query->where('im.movement_type', $movementType);
        }

        if (!empty($search)) {
            $query->where(function ($q) use ($search) {
                $q->where('p.name', 'like', "%{$search}%")
                  ->orWhere('p.sku', 'like', "%{$search}%")
                  ->orWhere('im.reference_id', 'like', "%{$search}%")
                  ->orWhere('im.notes', 'like', "%{$search}%");
            });
        }

        $movements = $query->select(
                'im.id',
                'im.outlet_id',
                'o.name as outlet_name',
                'im.product_id',
                'p.name as product_name',
                'p.sku',
                'im.movement_type',
                'im.quantity_change as quantity',
                'im.unit_cost',
                'im.reference_type',
                'im.reference_id',
                'im.notes',
                'u.name as user_name',
                'im.created_at'
            )
            ->orderBy('im.id', 'desc')
            ->limit(100)
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $movements,
        ]);
    }

    public function receive(Request $request)
    {
        $validated = $request->validate([
            'outlet_id' => 'required|integer|exists:outlets,id',
            'po_number' => 'nullable|string|max:100',
            'supplier_name' => 'nullable|string|max:255',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|integer|exists:products,id',
            'items.*.unit_id' => 'nullable|integer|exists:product_units,id',
            'items.*.quantity' => 'required|integer|min:1',
            'items.*.unit_cost' => 'nullable|numeric|min:0',
        ]);

        $userId = $request->user() ? $request->user()->id : 1;
        $outletId = $this->resolveOutletId($request, (int) $validated['outlet_id']);
        $settings = SettingsController::allSettings();
        $poPrefix = trim((string) ($settings['po_prefix'] ?? 'PO-')) ?: 'PO-';
        $poNumber = $validated['po_number'] ?? ($poPrefix . strtoupper(substr(uniqid(), -6)));

        DB::transaction(function () use ($validated, $userId, $outletId, $poNumber) {
            foreach ($validated['items'] as $item) {
                $productId = $item['product_id'];
                $rawQty = (int) $item['quantity'];
                $unitNote = '';
                $qty = $rawQty;

                if (!empty($item['unit_id']) && DB::getSchemaBuilder()->hasTable('product_units')) {
                    $unit = DB::table('product_units')
                        ->where('id', (int) $item['unit_id'])
                        ->where('product_id', $productId)
                        ->first();
                    if ($unit) {
                        $mult = max(1, (int) $unit->conversion_factor);
                        $qty = $rawQty * $mult;
                        $unitNote = " [{$rawQty} × {$unit->unit_name} = {$qty} base units]";
                    }
                }

                $unitCost = $item['unit_cost'] ?? null;

                // Update or insert balance
                $balance = DB::table('inventory_balances')
                    ->where('outlet_id', $outletId)
                    ->where('product_id', $productId)
                    ->first();

                if ($balance) {
                    $newOnHand = $balance->on_hand + $qty;
                    DB::table('inventory_balances')
                        ->where('id', $balance->id)
                        ->update([
                            'on_hand' => $newOnHand,
                            'available' => $newOnHand - $balance->reserved,
                            'updated_at' => now(),
                        ]);
                } else {
                    DB::table('inventory_balances')->insert([
                        'outlet_id' => $outletId,
                        'product_id' => $productId,
                        'on_hand' => $qty,
                        'reserved' => 0,
                        'available' => $qty,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }

                // Append to movements ledger
                DB::table('inventory_movements')->insert([
                    'outlet_id' => $outletId,
                    'product_id' => $productId,
                    'created_by' => $userId,
                    'movement_type' => 'receive',
                    'quantity_change' => $qty,
                    'unit_cost' => $unitCost,
                    'reference_type' => 'purchase_order',
                    'notes' => 'Stock received from PO: ' . $poNumber . (!empty($validated['supplier_name']) ? ' (' . $validated['supplier_name'] . ')' : '') . $unitNote,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Stock received successfully and ledger updated.',
            'po_number' => $poNumber,
        ]);
    }

    public function adjust(Request $request)
    {
        $validated = $request->validate([
            'outlet_id' => 'required|integer|exists:outlets,id',
            'product_id' => 'required|integer|exists:products,id',
            'quantity' => 'required|integer|min:1',
            'type' => 'required|string|in:increment,decrement',
            'reason' => 'required|string|in:spoilage,damaged,count_variance,found,other',
            'notes' => 'nullable|string|max:500',
        ]);

        $userId = $request->user() ? $request->user()->id : 1;
        $outletId = $this->resolveOutletId($request, (int) $validated['outlet_id']);
        $productId = $validated['product_id'];
        $qty = $validated['quantity'];
        $isIncrement = $validated['type'] === 'increment';
        $deltaQty = $isIncrement ? $qty : -$qty;

        DB::transaction(function () use ($validated, $userId, $outletId, $productId, $deltaQty) {
            $balance = DB::table('inventory_balances')
                ->where('outlet_id', $outletId)
                ->where('product_id', $productId)
                ->first();

            if ($balance) {
                $newOnHand = $balance->on_hand + $deltaQty;
                DB::table('inventory_balances')->where('id', $balance->id)->update([
                    'on_hand' => $newOnHand,
                    'available' => $newOnHand - $balance->reserved,
                    'updated_at' => now(),
                ]);
            } else {
                $initialOnHand = max(0, $deltaQty);
                DB::table('inventory_balances')->insert([
                    'outlet_id' => $outletId,
                    'product_id' => $productId,
                    'on_hand' => $initialOnHand,
                    'reserved' => 0,
                    'available' => $initialOnHand,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            // Append to movements ledger
            $adjCode = 'ADJ-' . strtoupper(substr(uniqid(), -6));
            DB::table('inventory_movements')->insert([
                'outlet_id' => $outletId,
                'product_id' => $productId,
                'created_by' => $userId,
                'movement_type' => 'adjustment',
                'quantity_change' => $deltaQty,
                'reference_type' => 'stock_adjustment',
                'notes' => '[' . $adjCode . '] Adjustment (' . ucfirst($validated['reason']) . '): ' . ($validated['notes'] ?? 'Manual stock count adjustment'),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Stock adjustment recorded successfully.',
        ]);
    }

    public function expired(Request $request)
    {
        $outletId = $this->resolveOutletId($request);
        $status = $request->query('status'); // 'expired', 'expiring_soon'
        $search = $request->query('q');

        $settings = SettingsController::allSettings();
        $expiryAlertDays = max(1, (int) ($settings['expiry_alert_days'] ?? 30));
        $today = now()->toDateString();
        $soonThreshold = now()->addDays($expiryAlertDays)->toDateString();

        $query = DB::table('products as p')
            ->leftJoin('inventory_balances as ib', function ($join) use ($outletId) {
                $join->on('p.id', '=', 'ib.product_id')
                     ->where('ib.outlet_id', '=', $outletId);
            })
            ->leftJoin('categories as c', 'p.category_id', '=', 'c.id')
            ->whereNotNull('p.expiry_date');

        if (!empty($search)) {
            $query->where(function ($q) use ($search) {
                $q->where('p.name', 'like', "%{$search}%")
                  ->orWhere('p.sku', 'like', "%{$search}%");
            });
        }

        if ($status === 'expired') {
            $query->where('p.expiry_date', '<', $today);
        } elseif ($status === 'expiring_soon') {
            $query->whereBetween('p.expiry_date', [$today, $soonThreshold]);
        } else {
            $query->where('p.expiry_date', '<=', $soonThreshold);
        }

        $items = $query->select(
                'p.id as product_id',
                'p.name as product_name',
                'p.sku',
                'p.barcode',
                'p.selling_price as price',
                'p.cost_price',
                'p.image_url as image',
                'p.expiry_date',
                'c.name as category_name',
                DB::raw('COALESCE(ib.on_hand, 0) as on_hand')
            )
            ->orderBy('p.expiry_date', 'asc')
            ->get()
            ->map(function ($item) use ($today) {
                $daysLeft = (int) now()->startOfDay()->diffInDays(\Carbon\Carbon::parse($item->expiry_date)->startOfDay(), false);
                $item->days_left = $daysLeft;
                $item->status = $item->expiry_date < $today ? 'expired' : 'expiring_soon';
                return $item;
            });

        return response()->json([
            'status' => 'success',
            'data' => $items,
        ]);
    }
}
