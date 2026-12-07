<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PurchaseOrderController extends Controller
{
    public function index(Request $request)
    {
        $query = DB::table('purchase_orders as po')
            ->leftJoin('suppliers as s', 'po.supplier_id', '=', 's.id')
            ->leftJoin('outlets as o', 'po.outlet_id', '=', 'o.id')
            ->leftJoin('users as u', 'po.created_by', '=', 'u.id')
            ->select(
                'po.*',
                's.name as supplier_name',
                'o.name as outlet_name',
                'u.name as created_by_name'
            );

        if ($request->filled('outlet_id')) {
            $query->where('po.outlet_id', $request->outlet_id);
        }

        if ($request->filled('status')) {
            $query->where('po.status', $request->status);
        }

        if ($request->filled('supplier_id')) {
            $query->where('po.supplier_id', $request->supplier_id);
        }

        if ($request->filled('q')) {
            $q = $request->q;
            $query->where(function ($sub) use ($q) {
                $sub->where('po.po_number', 'like', "%{$q}%")
                    ->orWhere('s.name', 'like', "%{$q}%");
            });
        }

        $orders = $query->orderByDesc('po.id')->limit(100)->get();

        return response()->json([
            'status' => 'success',
            'data' => $orders,
        ]);
    }

    public function show($id)
    {
        $order = DB::table('purchase_orders as po')
            ->leftJoin('suppliers as s', 'po.supplier_id', '=', 's.id')
            ->leftJoin('outlets as o', 'po.outlet_id', '=', 'o.id')
            ->select('po.*', 's.name as supplier_name', 'o.name as outlet_name')
            ->where('po.id', $id)
            ->first();

        if (!$order) {
            return response()->json(['status' => 'error', 'message' => 'Purchase order not found.'], 404);
        }

        $items = DB::table('purchase_order_items as poi')
            ->join('products as p', 'poi.product_id', '=', 'p.id')
            ->where('poi.purchase_order_id', $id)
            ->select('poi.*', 'p.name as product_name', 'p.sku')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => [
                'order' => $order,
                'items' => $items,
            ],
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'outlet_id' => 'nullable|integer|exists:outlets,id',
            'supplier_id' => 'required|integer|exists:suppliers,id',
            'status' => 'nullable|in:draft,ordered',
            'expected_date' => 'nullable|date',
            'notes' => 'nullable|string',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|integer|exists:products,id',
            'items.*.quantity' => 'required|integer|min:1',
            'items.*.unit_cost' => 'required|numeric|min:0',
        ]);

        $user = $request->user();
        $outletId = $validated['outlet_id'] ?? $user->outlet_id ?? 1;
        $status = $validated['status'] ?? 'ordered';
        $settings = SettingsController::allSettings();
        $poPrefix = trim((string) ($settings['po_prefix'] ?? 'PO-')) ?: 'PO-';
        $poNumber = $poPrefix . date('ymd') . '-' . strtoupper(substr(uniqid(), -4));

        $orderId = DB::transaction(function () use ($validated, $user, $outletId, $status, $poNumber) {
            $total = 0;
            foreach ($validated['items'] as $item) {
                $total += ((int) $item['quantity']) * ((float) $item['unit_cost']);
            }

            $id = DB::table('purchase_orders')->insertGetId([
                'po_number' => $poNumber,
                'outlet_id' => $outletId,
                'supplier_id' => $validated['supplier_id'],
                'created_by' => $user->id,
                'status' => $status,
                'total_amount' => $total,
                'expected_date' => $validated['expected_date'] ?? null,
                'notes' => $validated['notes'] ?? null,
                'ordered_at' => $status === 'ordered' ? now() : null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            foreach ($validated['items'] as $item) {
                $qty = (int) $item['quantity'];
                $cost = (float) $item['unit_cost'];
                DB::table('purchase_order_items')->insert([
                    'purchase_order_id' => $id,
                    'product_id' => $item['product_id'],
                    'quantity_ordered' => $qty,
                    'quantity_received' => 0,
                    'unit_cost' => $cost,
                    'subtotal' => $qty * $cost,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            return $id;
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Purchase order created.',
            'data' => ['id' => $orderId, 'po_number' => $poNumber],
        ], 201);
    }

    public function update(Request $request, $id)
    {
        $order = DB::table('purchase_orders')->where('id', $id)->first();
        if (!$order) {
            return response()->json(['status' => 'error', 'message' => 'Purchase order not found.'], 404);
        }

        if (in_array($order->status, ['received', 'partially_received'], true)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Purchase orders with received stock cannot be edited.',
            ], 422);
        }

        $validated = $request->validate([
            'outlet_id' => 'nullable|integer|exists:outlets,id',
            'supplier_id' => 'required|integer|exists:suppliers,id',
            'status' => 'nullable|in:draft,ordered,cancelled',
            'expected_date' => 'nullable|date',
            'notes' => 'nullable|string',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|integer|exists:products,id',
            'items.*.quantity' => 'required|integer|min:1',
            'items.*.unit_cost' => 'required|numeric|min:0',
        ]);

        $nextStatus = $validated['status'] ?? $order->status;

        DB::transaction(function () use ($order, $validated, $nextStatus) {
            $total = 0;
            foreach ($validated['items'] as $item) {
                $total += ((int) $item['quantity']) * ((float) $item['unit_cost']);
            }

            DB::table('purchase_orders')->where('id', $order->id)->update([
                'outlet_id' => $validated['outlet_id'] ?? $order->outlet_id,
                'supplier_id' => $validated['supplier_id'],
                'status' => $nextStatus,
                'total_amount' => $total,
                'expected_date' => $validated['expected_date'] ?? null,
                'notes' => $validated['notes'] ?? null,
                'ordered_at' => $nextStatus === 'ordered' ? ($order->ordered_at ?? now()) : $order->ordered_at,
                'updated_at' => now(),
            ]);

            DB::table('purchase_order_items')->where('purchase_order_id', $order->id)->delete();

            foreach ($validated['items'] as $item) {
                $qty = (int) $item['quantity'];
                $cost = (float) $item['unit_cost'];
                DB::table('purchase_order_items')->insert([
                    'purchase_order_id' => $order->id,
                    'product_id' => $item['product_id'],
                    'quantity_ordered' => $qty,
                    'quantity_received' => 0,
                    'unit_cost' => $cost,
                    'subtotal' => $qty * $cost,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        });

        AuditLogger::log($request, 'purchase_order.updated', 'purchase_order', $order->id, "Updated PO {$order->po_number}");

        return response()->json([
            'status' => 'success',
            'message' => 'Purchase order updated.',
        ]);
    }

    public function destroy(Request $request, $id)
    {
        $order = DB::table('purchase_orders')->where('id', $id)->first();
        if (!$order) {
            return response()->json(['status' => 'error', 'message' => 'Purchase order not found.'], 404);
        }

        if (in_array($order->status, ['received', 'partially_received'], true)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Purchase orders with received stock cannot be deleted.',
            ], 422);
        }

        DB::transaction(function () use ($order) {
            DB::table('purchase_order_items')->where('purchase_order_id', $order->id)->delete();
            DB::table('purchase_orders')->where('id', $order->id)->delete();
        });

        AuditLogger::log($request, 'purchase_order.deleted', 'purchase_order', $order->id, "Deleted PO {$order->po_number}");

        return response()->json([
            'status' => 'success',
            'message' => 'Purchase order deleted.',
        ]);
    }

    public function updateStatus(Request $request, $id)
    {
        $validated = $request->validate([
            'status' => 'required|in:ordered,cancelled',
        ]);

        $order = DB::table('purchase_orders')->where('id', $id)->first();
        if (!$order) {
            return response()->json(['status' => 'error', 'message' => 'Purchase order not found.'], 404);
        }

        if ($order->status === 'received') {
            return response()->json(['status' => 'error', 'message' => 'Received PO cannot be changed.'], 422);
        }

        DB::table('purchase_orders')->where('id', $id)->update([
            'status' => $validated['status'],
            'ordered_at' => $validated['status'] === 'ordered' ? ($order->ordered_at ?? now()) : $order->ordered_at,
            'updated_at' => now(),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => "Purchase order marked as {$validated['status']}.",
        ]);
    }

    public function receive(Request $request, $id)
    {
        $order = DB::table('purchase_orders')->where('id', $id)->first();
        if (!$order) {
            return response()->json(['status' => 'error', 'message' => 'Purchase order not found.'], 404);
        }

        if (in_array($order->status, ['received', 'cancelled'], true)) {
            return response()->json(['status' => 'error', 'message' => 'Purchase order is already finalized.'], 422);
        }

        $validated = $request->validate([
            'items' => 'nullable|array',
            'items.*.id' => 'required_with:items|integer',
            'items.*.receive_qty' => 'required_with:items|integer|min:0',
        ]);

        $userId = $request->user()->id;

        DB::transaction(function () use ($order, $validated, $userId) {
            $poItems = DB::table('purchase_order_items')->where('purchase_order_id', $order->id)->get();
            $overrideMap = [];
            if (!empty($validated['items'])) {
                foreach ($validated['items'] as $entry) {
                    $overrideMap[(int) $entry['id']] = (int) $entry['receive_qty'];
                }
            }

            foreach ($poItems as $item) {
                $remaining = max(0, $item->quantity_ordered - $item->quantity_received);
                $receiveNow = array_key_exists($item->id, $overrideMap)
                    ? min($remaining, $overrideMap[$item->id])
                    : $remaining;

                if ($receiveNow <= 0) {
                    continue;
                }

                DB::table('purchase_order_items')->where('id', $item->id)->update([
                    'quantity_received' => $item->quantity_received + $receiveNow,
                    'updated_at' => now(),
                ]);

                $balance = DB::table('inventory_balances')
                    ->where('outlet_id', $order->outlet_id)
                    ->where('product_id', $item->product_id)
                    ->first();

                if ($balance) {
                    DB::table('inventory_balances')->where('id', $balance->id)->update([
                        'on_hand' => $balance->on_hand + $receiveNow,
                        'available' => $balance->available + $receiveNow,
                        'updated_at' => now(),
                    ]);
                } else {
                    DB::table('inventory_balances')->insert([
                        'outlet_id' => $order->outlet_id,
                        'product_id' => $item->product_id,
                        'on_hand' => $receiveNow,
                        'reserved' => 0,
                        'available' => $receiveNow,
                        'updated_at' => now(),
                    ]);
                }

                DB::table('inventory_movements')->insert([
                    'outlet_id' => $order->outlet_id,
                    'product_id' => $item->product_id,
                    'created_by' => $userId,
                    'movement_type' => 'purchase_receive',
                    'quantity_change' => $receiveNow,
                    'unit_cost' => $item->unit_cost,
                    'reference_type' => 'purchase_order',
                    'reference_id' => $order->id,
                    'notes' => "PO {$order->po_number}",
                    'created_at' => now(),
                ]);

                if ((float) $item->unit_cost > 0) {
                    DB::table('products')->where('id', $item->product_id)->update([
                        'cost_price' => $item->unit_cost,
                        'updated_at' => now(),
                    ]);
                }
            }

            $updatedItems = DB::table('purchase_order_items')->where('purchase_order_id', $order->id)->get();
            $allReceived = $updatedItems->every(fn ($i) => $i->quantity_received >= $i->quantity_ordered);
            $anyReceived = $updatedItems->some(fn ($i) => $i->quantity_received > 0);

            $nextStatus = $allReceived ? 'received' : ($anyReceived ? 'partially_received' : $order->status);

            DB::table('purchase_orders')->where('id', $order->id)->update([
                'status' => $nextStatus,
                'received_at' => $allReceived ? now() : $order->received_at,
                'updated_at' => now(),
            ]);
        });

        AuditLogger::log($request, 'purchase_order.received', 'purchase_order', $order->id, "Received stock for {$order->po_number}");

        return response()->json([
            'status' => 'success',
            'message' => 'Purchase order stock received.',
        ]);
    }
}
