<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CartController extends Controller
{
    public function hold(Request $request)
    {
        $validated = $request->validate([
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|integer',
            'items.*.unit_id' => 'nullable|integer',
            'items.*.unit_name' => 'nullable|string|max:64',
            'items.*.unit_multiplier' => 'nullable|integer|min:1',
            'items.*.name' => 'required|string',
            'items.*.price' => 'required|numeric',
            'items.*.qty' => 'required|integer|min:1',
            'customer_name' => 'nullable|string|max:255',
            'note' => 'nullable|string|max:500',
            'outlet_id' => 'nullable|integer',
        ]);

        $user = $request->user();
        $outletId = $user->role === 'super_admin'
            ? ($validated['outlet_id'] ?? $user->outlet_id ?? 1)
            : ($user->outlet_id ?? 1);

        $holdCode = 'HOLD-' . strtoupper(Str::random(5));
        $totalItems = array_sum(array_column($validated['items'], 'qty'));

        DB::table('held_carts')->insert([
            'hold_code' => $holdCode,
            'outlet_id' => $outletId,
            'user_id' => $user->id,
            'customer_name' => $validated['customer_name'] ?? 'Walk-in Customer',
            'note' => $validated['note'] ?? '',
            'items' => json_encode($validated['items']),
            'total_items' => $totalItems,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => "Cart held successfully with code {$holdCode}.",
            'data' => [
                'id' => $holdCode,
                'user_name' => $user->name ?? 'Cashier',
                'customer_name' => $validated['customer_name'] ?? 'Walk-in Customer',
                'note' => $validated['note'] ?? '',
                'items' => $validated['items'],
                'total_items' => $totalItems,
                'held_at' => now()->toIso8601String(),
            ],
        ], 201);
    }

    public function held(Request $request)
    {
        $user = $request->user();
        $outletId = $user->role === 'super_admin'
            ? (int) $request->query('outlet_id', $user->outlet_id ?? 1)
            : (int) ($user->outlet_id ?? 1);

        $carts = DB::table('held_carts as hc')
            ->leftJoin('users as u', 'hc.user_id', '=', 'u.id')
            ->where('hc.outlet_id', $outletId)
            ->orderByDesc('hc.id')
            ->select('hc.*', 'u.name as user_name')
            ->get()
            ->map(fn ($row) => [
                'id' => $row->hold_code,
                'user_name' => $row->user_name ?? 'Cashier',
                'customer_name' => $row->customer_name,
                'note' => $row->note ?? '',
                'items' => json_decode($row->items, true) ?? [],
                'total_items' => (int) $row->total_items,
                'held_at' => $row->created_at,
            ]);

        return response()->json([
            'status' => 'success',
            'data' => $carts,
        ]);
    }

    public function resume(Request $request, $id)
    {
        $user = $request->user();
        $outletId = $user->role === 'super_admin'
            ? (int) $request->query('outlet_id', $user->outlet_id ?? 1)
            : (int) ($user->outlet_id ?? 1);

        $row = DB::table('held_carts as hc')
            ->leftJoin('users as u', 'hc.user_id', '=', 'u.id')
            ->where('hc.hold_code', $id)
            ->where('hc.outlet_id', $outletId)
            ->select('hc.*', 'u.name as user_name')
            ->first();

        if (!$row) {
            return response()->json([
                'status' => 'error',
                'message' => 'Held cart not found or already resumed.',
            ], 404);
        }

        DB::table('held_carts')->where('id', $row->id)->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Cart resumed successfully.',
            'data' => [
                'id' => $row->hold_code,
                'user_name' => $row->user_name ?? 'Cashier',
                'customer_name' => $row->customer_name,
                'note' => $row->note ?? '',
                'items' => json_decode($row->items, true) ?? [],
                'total_items' => (int) $row->total_items,
                'held_at' => $row->created_at,
            ],
        ]);
    }

    public function destroy(Request $request, $id)
    {
        $user = $request->user();
        $outletId = $user->role === 'super_admin'
            ? (int) $request->query('outlet_id', $user->outlet_id ?? 1)
            : (int) ($user->outlet_id ?? 1);

        DB::table('held_carts')
            ->where('hold_code', $id)
            ->where('outlet_id', $outletId)
            ->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Held cart discarded.',
        ]);
    }
}
