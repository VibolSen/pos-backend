<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class RestaurantController extends Controller
{
    public function tablesIndex(Request $request)
    {
        $query = DB::table('restaurant_tables as t')
            ->leftJoin('users as u', 't.assigned_user_id', '=', 'u.id')
            ->leftJoin('outlets as o', 't.outlet_id', '=', 'o.id')
            ->select('t.*', 'u.name as assigned_user_name', 'o.name as outlet_name');

        if ($request->filled('outlet_id')) {
            $query->where('t.outlet_id', (int) $request->outlet_id);
        }
        if ($request->filled('status')) {
            $query->where('t.status', $request->status);
        }

        $tables = $query->orderBy('t.zone')->orderBy('t.name')->get();

        return response()->json([
            'status' => 'success',
            'data' => $tables,
        ]);
    }

    public function tablesStore(Request $request)
    {
        $validated = $request->validate([
            'outlet_id' => 'nullable|integer|exists:outlets,id',
            'name' => 'required|string|max:64',
            'zone' => 'nullable|string|max:64',
            'seats' => 'nullable|integer|min:1|max:50',
            'status' => 'nullable|in:open,occupied,waiting_bill,cleaning',
            'notes' => 'nullable|string|max:500',
        ]);

        $id = DB::table('restaurant_tables')->insertGetId([
            'outlet_id' => $validated['outlet_id'] ?? ($request->user()->outlet_id ?? 1),
            'name' => $validated['name'],
            'zone' => $validated['zone'] ?? 'Main Hall',
            'seats' => $validated['seats'] ?? 4,
            'status' => $validated['status'] ?? 'open',
            'notes' => $validated['notes'] ?? null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        AuditLogger::log($request, 'restaurant_table.created', 'restaurant_table', $id, "Created table {$validated['name']}");

        return response()->json([
            'status' => 'success',
            'message' => 'Table created.',
            'data' => DB::table('restaurant_tables')->where('id', $id)->first(),
        ], 201);
    }

    public function tablesUpdate(Request $request, $id)
    {
        $table = DB::table('restaurant_tables')->where('id', $id)->first();
        if (!$table) {
            return response()->json(['status' => 'error', 'message' => 'Table not found.'], 404);
        }

        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:64',
            'zone' => 'nullable|string|max:64',
            'seats' => 'nullable|integer|min:1|max:50',
            'status' => 'nullable|in:open,occupied,waiting_bill,cleaning',
            'assigned_user_id' => 'nullable|integer|exists:users,id',
            'notes' => 'nullable|string|max:500',
        ]);

        DB::table('restaurant_tables')->where('id', $id)->update(array_merge($validated, [
            'updated_at' => now(),
        ]));

        return response()->json([
            'status' => 'success',
            'message' => 'Table updated.',
            'data' => DB::table('restaurant_tables')->where('id', $id)->first(),
        ]);
    }

    public function tablesDestroy(Request $request, $id)
    {
        $deleted = DB::table('restaurant_tables')->where('id', $id)->delete();
        if (!$deleted) {
            return response()->json(['status' => 'error', 'message' => 'Table not found.'], 404);
        }
        AuditLogger::log($request, 'restaurant_table.deleted', 'restaurant_table', (int) $id, "Deleted table #{$id}");
        return response()->json(['status' => 'success', 'message' => 'Table deleted.']);
    }

    public function tablesStatus(Request $request, $id)
    {
        $table = DB::table('restaurant_tables')->where('id', $id)->first();
        if (!$table) {
            return response()->json(['status' => 'error', 'message' => 'Table not found.'], 404);
        }

        $validated = $request->validate([
            'status' => 'required|in:open,occupied,waiting_bill,cleaning',
        ]);

        DB::table('restaurant_tables')->where('id', $id)->update([
            'status' => $validated['status'],
            'assigned_user_id' => $validated['status'] === 'open' ? null : ($table->assigned_user_id ?? $request->user()->id),
            'updated_at' => now(),
        ]);

        return response()->json([
            'status' => 'success',
            'data' => DB::table('restaurant_tables')->where('id', $id)->first(),
        ]);
    }

    public function tablesTransfer(Request $request, $id)
    {
        $source = DB::table('restaurant_tables')->where('id', $id)->first();
        if (!$source) {
            return response()->json(['status' => 'error', 'message' => 'Source table not found.'], 404);
        }

        $validated = $request->validate([
            'target_table_id' => 'required|integer|exists:restaurant_tables,id',
        ]);

        $targetId = (int) $validated['target_table_id'];
        if ($targetId === (int) $id) {
            return response()->json(['status' => 'error', 'message' => 'Target table must be different.'], 422);
        }

        DB::transaction(function () use ($id, $targetId, $source) {
            DB::table('kitchen_orders')
                ->where('table_id', $id)
                ->whereIn('status', ['pending', 'preparing', 'ready'])
                ->update(['table_id' => $targetId, 'updated_at' => now()]);

            DB::table('restaurant_tables')->where('id', $targetId)->update([
                'status' => 'occupied',
                'assigned_user_id' => $source->assigned_user_id,
                'updated_at' => now(),
            ]);

            DB::table('restaurant_tables')->where('id', $id)->update([
                'status' => 'open',
                'assigned_user_id' => null,
                'updated_at' => now(),
            ]);
        });

        AuditLogger::log($request, 'restaurant_table.transferred', 'restaurant_table', (int) $id, "Transferred table #{$id} to #{$targetId}");

        return response()->json([
            'status' => 'success',
            'message' => 'Table orders transferred.',
        ]);
    }

    // ─── Product Modifiers ──────────────────────────────────────────────────

    public function modifiersIndex(Request $request)
    {
        $query = DB::table('product_modifiers as m')
            ->leftJoin('products as p', 'm.product_id', '=', 'p.id')
            ->select('m.*', 'p.name as product_name')
            ->where('m.is_active', true);

        if ($request->filled('product_id')) {
            $pid = (int) $request->product_id;
            $query->where(function ($sub) use ($pid) {
                $sub->where('m.product_id', $pid)->orWhereNull('m.product_id');
            });
        }

        $modifiers = $query->orderBy('m.group_name')->orderBy('m.name')->get();

        return response()->json([
            'status' => 'success',
            'data' => $modifiers,
        ]);
    }

    public function modifiersStore(Request $request)
    {
        $validated = $request->validate([
            'product_id' => 'nullable|integer|exists:products,id',
            'group_name' => 'nullable|string|max:64',
            'name' => 'required|string|max:100',
            'price_delta' => 'nullable|numeric',
            'is_required' => 'nullable|boolean',
        ]);

        $id = DB::table('product_modifiers')->insertGetId([
            'product_id' => $validated['product_id'] ?? null,
            'group_name' => $validated['group_name'] ?? 'Add-ons',
            'name' => $validated['name'],
            'price_delta' => $validated['price_delta'] ?? 0,
            'is_required' => !empty($validated['is_required']),
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Modifier created.',
            'data' => DB::table('product_modifiers')->where('id', $id)->first(),
        ], 201);
    }

    public function modifiersDestroy($id)
    {
        $deleted = DB::table('product_modifiers')->where('id', $id)->delete();
        if (!$deleted) {
            return response()->json(['status' => 'error', 'message' => 'Modifier not found.'], 404);
        }
        return response()->json(['status' => 'success', 'message' => 'Modifier deleted.']);
    }

    // ─── Kitchen Display System (KDS) ───────────────────────────────────────

    public function kdsIndex(Request $request)
    {
        $query = DB::table('kitchen_orders as k')
            ->leftJoin('restaurant_tables as t', 'k.table_id', '=', 't.id')
            ->select('k.*', 't.name as table_name', 't.zone as table_zone');

        if ($request->filled('outlet_id')) {
            $query->where('k.outlet_id', (int) $request->outlet_id);
        }
        if ($request->filled('status') && $request->status !== 'all') {
            $query->where('k.status', $request->status);
        } else {
            $query->whereIn('k.status', ['pending', 'preparing', 'ready']);
        }
        if ($request->filled('station')) {
            $query->where('k.station', $request->station);
        }

        $orders = $query->orderBy('k.id')->limit(100)->get()->map(function ($row) {
            $row->items = json_decode($row->items, true) ?? [];
            return $row;
        });

        return response()->json([
            'status' => 'success',
            'data' => $orders,
        ]);
    }

    public function kdsStore(Request $request)
    {
        $validated = $request->validate([
            'outlet_id' => 'nullable|integer|exists:outlets,id',
            'sale_id' => 'nullable|integer|exists:sales,id',
            'table_id' => 'nullable|integer|exists:restaurant_tables,id',
            'order_type' => 'nullable|in:dine_in,takeaway,delivery',
            'station' => 'nullable|string|max:64',
            'notes' => 'nullable|string|max:500',
            'items' => 'required|array|min:1',
            'items.*.name' => 'required|string|max:255',
            'items.*.quantity' => 'required|numeric|min:0.01',
            'items.*.unit_name' => 'nullable|string|max:64',
            'items.*.modifiers' => 'nullable|array',
            'items.*.notes' => 'nullable|string|max:255',
        ]);

        $ticketNumber = 'KOT-' . now()->format('His') . '-' . strtoupper(substr(md5(uniqid('', true)), 0, 4));
        $outletId = $validated['outlet_id'] ?? ($request->user()->outlet_id ?? 1);

        $id = DB::table('kitchen_orders')->insertGetId([
            'outlet_id' => $outletId,
            'sale_id' => $validated['sale_id'] ?? null,
            'table_id' => $validated['table_id'] ?? null,
            'ticket_number' => $ticketNumber,
            'order_type' => $validated['order_type'] ?? 'dine_in',
            'station' => $validated['station'] ?? 'Kitchen',
            'status' => 'pending',
            'items' => json_encode($validated['items']),
            'notes' => $validated['notes'] ?? null,
            'fired_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if (!empty($validated['table_id'])) {
            DB::table('restaurant_tables')->where('id', $validated['table_id'])->update([
                'status' => 'occupied',
                'assigned_user_id' => $request->user()->id,
                'updated_at' => now(),
            ]);
        }

        $order = DB::table('kitchen_orders')->where('id', $id)->first();
        $order->items = json_decode($order->items, true) ?? [];

        return response()->json([
            'status' => 'success',
            'message' => "Order {$ticketNumber} fired to kitchen.",
            'data' => $order,
        ], 201);
    }

    public function kdsUpdateStatus(Request $request, $id)
    {
        $order = DB::table('kitchen_orders')->where('id', $id)->first();
        if (!$order) {
            return response()->json(['status' => 'error', 'message' => 'Kitchen order not found.'], 404);
        }

        $validated = $request->validate([
            'status' => 'required|in:pending,preparing,ready,served',
        ]);

        $update = [
            'status' => $validated['status'],
            'updated_at' => now(),
        ];
        if ($validated['status'] === 'served') {
            $update['completed_at'] = now();
        }

        DB::table('kitchen_orders')->where('id', $id)->update($update);

        $updated = DB::table('kitchen_orders')->where('id', $id)->first();
        $updated->items = json_decode($updated->items, true) ?? [];

        return response()->json([
            'status' => 'success',
            'message' => 'Kitchen ticket updated.',
            'data' => $updated,
        ]);
    }
}
