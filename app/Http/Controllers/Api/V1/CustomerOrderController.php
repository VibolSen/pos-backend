<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CustomerOrderController extends Controller
{
    public function myOrders(Request $request)
    {
        $orders = DB::table('customer_orders as co')
            ->leftJoin('outlets as o', 'co.outlet_id', '=', 'o.id')
            ->where('co.user_id', $request->user()->id)
            ->select('co.*', 'o.name as outlet_name')
            ->orderByDesc('co.id')
            ->limit(50)
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $orders,
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'outlet_id' => 'nullable|integer|exists:outlets,id',
            'notes' => 'nullable|string|max:500',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|integer|exists:products,id',
            'items.*.quantity' => 'required|integer|min:1',
        ]);

        $user = $request->user();
        $outletId = $validated['outlet_id'] ?? $user->outlet_id ?? 1;
        $orderNumber = 'ORD-' . date('ymd') . '-' . strtoupper(substr(uniqid(), -4));

        $order = DB::transaction(function () use ($validated, $user, $outletId, $orderNumber) {
            $total = 0;
            $resolved = [];
            foreach ($validated['items'] as $item) {
                $product = DB::table('products')->where('id', $item['product_id'])->first();
                $unitPrice = (float) ($product->selling_price ?? 0);
                $qty = (int) $item['quantity'];
                $subtotal = $unitPrice * $qty;
                $total += $subtotal;
                $resolved[] = [
                    'product_id' => $item['product_id'],
                    'quantity' => $qty,
                    'unit_price' => $unitPrice,
                    'subtotal' => $subtotal,
                ];
            }

            $orderId = DB::table('customer_orders')->insertGetId([
                'order_number' => $orderNumber,
                'user_id' => $user->id,
                'outlet_id' => $outletId,
                'status' => 'pending',
                'total_amount' => $total,
                'notes' => $validated['notes'] ?? null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            foreach ($resolved as $line) {
                DB::table('customer_order_items')->insert([
                    'customer_order_id' => $orderId,
                    'product_id' => $line['product_id'],
                    'quantity' => $line['quantity'],
                    'unit_price' => $line['unit_price'],
                    'subtotal' => $line['subtotal'],
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            return DB::table('customer_orders')->where('id', $orderId)->first();
        });

        return response()->json([
            'status' => 'success',
            'message' => "Pickup order {$orderNumber} placed!",
            'data' => $order,
        ], 201);
    }

    public function update(Request $request, $id)
    {
        $order = DB::table('customer_orders')
            ->where('id', $id)
            ->where('user_id', $request->user()->id)
            ->first();

        if (!$order) {
            return response()->json(['status' => 'error', 'message' => 'Order not found.'], 404);
        }

        if ($order->status !== 'pending') {
            return response()->json([
                'status' => 'error',
                'message' => 'Only pending orders can be updated or cancelled.',
            ], 422);
        }

        $validated = $request->validate([
            'notes' => 'nullable|string|max:500',
            'status' => 'nullable|in:pending,cancelled',
        ]);

        DB::table('customer_orders')->where('id', $id)->update([
            'notes' => array_key_exists('notes', $validated) ? $validated['notes'] : $order->notes,
            'status' => $validated['status'] ?? $order->status,
            'updated_at' => now(),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => ($validated['status'] ?? null) === 'cancelled'
                ? "Order {$order->order_number} cancelled."
                : "Order {$order->order_number} updated.",
            'data' => DB::table('customer_orders')->where('id', $id)->first(),
        ]);
    }

    public function destroy(Request $request, $id)
    {
        $order = DB::table('customer_orders')
            ->where('id', $id)
            ->where('user_id', $request->user()->id)
            ->first();

        if (!$order) {
            return response()->json(['status' => 'error', 'message' => 'Order not found.'], 404);
        }

        if (!in_array($order->status, ['pending', 'cancelled'], true)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Completed or processing orders cannot be deleted.',
            ], 422);
        }

        DB::transaction(function () use ($id) {
            DB::table('customer_order_items')->where('customer_order_id', $id)->delete();
            DB::table('customer_orders')->where('id', $id)->delete();
        });

        return response()->json([
            'status' => 'success',
            'message' => "Order {$order->order_number} deleted.",
        ]);
    }
}
