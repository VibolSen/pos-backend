<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class StockTransferController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        $outletId = $user->role === 'super_admin'
            ? $request->query('outlet_id')
            : ($user->outlet_id ?? 1);

        $query = DB::table('stock_transfers as st')
            ->join('outlets as fo', 'st.from_outlet_id', '=', 'fo.id')
            ->join('outlets as to', 'st.to_outlet_id', '=', 'to.id')
            ->leftJoin('users as u', 'st.user_id', '=', 'u.id');

        if (!empty($outletId)) {
            $query->where(function ($q) use ($outletId) {
                $q->where('st.from_outlet_id', $outletId)
                  ->orWhere('st.to_outlet_id', $outletId);
            });
        }

        $transfers = $query->select(
            'st.*',
            'fo.name as from_outlet_name',
            'to.name as to_outlet_name',
            'u.name as created_by_name'
        )
            ->orderByDesc('st.id')
            ->limit(100)
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $transfers,
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'from_outlet_id' => 'required|integer|exists:outlets,id',
            'to_outlet_id' => 'required|integer|exists:outlets,id|different:from_outlet_id',
            'notes' => 'nullable|string|max:500',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|integer|exists:products,id',
            'items.*.quantity' => 'required|integer|min:1',
        ]);

        $transferNumber = 'TRF-' . date('Ymd') . '-' . strtoupper(substr(uniqid(), -5));
        $userId = $request->user()->id;

        $transferId = DB::transaction(function () use ($validated, $transferNumber, $userId) {
            $id = DB::table('stock_transfers')->insertGetId([
                'transfer_number' => $transferNumber,
                'from_outlet_id' => $validated['from_outlet_id'],
                'to_outlet_id' => $validated['to_outlet_id'],
                'user_id' => $userId,
                'status' => 'dispatched',
                'dispatched_at' => now(),
                'notes' => $validated['notes'] ?? null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            foreach ($validated['items'] as $item) {
                DB::table('stock_transfer_lines')->insert([
                    'transfer_id' => $id,
                    'product_id' => $item['product_id'],
                    'quantity' => $item['quantity'],
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                $balance = DB::table('inventory_balances')
                    ->where('outlet_id', $validated['from_outlet_id'])
                    ->where('product_id', $item['product_id'])
                    ->lockForUpdate()
                    ->first();

                if ($balance) {
                    $newOnHand = $balance->on_hand - $item['quantity'];
                    DB::table('inventory_balances')->where('id', $balance->id)->update([
                        'on_hand' => $newOnHand,
                        'available' => $newOnHand - $balance->reserved,
                        'updated_at' => now(),
                    ]);
                }

                DB::table('inventory_movements')->insert([
                    'outlet_id' => $validated['from_outlet_id'],
                    'product_id' => $item['product_id'],
                    'quantity_change' => -$item['quantity'],
                    'movement_type' => 'transfer',
                    'reference_type' => 'StockTransfer',
                    'reference_id' => $id,
                    'created_by' => $userId,
                    'notes' => "Dispatched {$transferNumber} to outlet #{$validated['to_outlet_id']}",
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            return $id;
        });

        return response()->json([
            'status' => 'success',
            'message' => "Stock transfer {$transferNumber} dispatched.",
            'data' => ['id' => $transferId, 'transfer_number' => $transferNumber],
        ], 201);
    }

    public function receive(Request $request, $id)
    {
        return DB::transaction(function () use ($request, $id) {
            $transfer = DB::table('stock_transfers')->where('id', $id)->lockForUpdate()->first();
            if (!$transfer) {
                return response()->json(['status' => 'error', 'message' => 'Stock transfer not found.'], 404);
            }
            if ($transfer->status !== 'dispatched') {
                return response()->json([
                    'status' => 'error',
                    'message' => "Transfer cannot be received (status: {$transfer->status}).",
                ], 422);
            }

            $lines = DB::table('stock_transfer_lines')->where('transfer_id', $transfer->id)->get();
            $userId = $request->user()->id;

            foreach ($lines as $line) {
                $balance = DB::table('inventory_balances')
                    ->where('outlet_id', $transfer->to_outlet_id)
                    ->where('product_id', $line->product_id)
                    ->lockForUpdate()
                    ->first();

                if ($balance) {
                    $newOnHand = $balance->on_hand + $line->quantity;
                    DB::table('inventory_balances')->where('id', $balance->id)->update([
                        'on_hand' => $newOnHand,
                        'available' => $newOnHand - $balance->reserved,
                        'updated_at' => now(),
                    ]);
                } else {
                    DB::table('inventory_balances')->insert([
                        'outlet_id' => $transfer->to_outlet_id,
                        'product_id' => $line->product_id,
                        'on_hand' => $line->quantity,
                        'reserved' => 0,
                        'available' => $line->quantity,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }

                DB::table('inventory_movements')->insert([
                    'outlet_id' => $transfer->to_outlet_id,
                    'product_id' => $line->product_id,
                    'quantity_change' => $line->quantity,
                    'movement_type' => 'transfer',
                    'reference_type' => 'StockTransfer',
                    'reference_id' => $transfer->id,
                    'created_by' => $userId,
                    'notes' => "Received {$transfer->transfer_number} from outlet #{$transfer->from_outlet_id}",
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            DB::table('stock_transfers')->where('id', $transfer->id)->update([
                'status' => 'received',
                'received_at' => now(),
                'updated_at' => now(),
            ]);

            return response()->json([
                'status' => 'success',
                'message' => "Stock transfer {$transfer->transfer_number} received.",
            ]);
        });
    }

    public function show($id)
    {
        $transfer = DB::table('stock_transfers as st')
            ->join('outlets as fo', 'st.from_outlet_id', '=', 'fo.id')
            ->join('outlets as to', 'st.to_outlet_id', '=', 'to.id')
            ->leftJoin('users as u', 'st.user_id', '=', 'u.id')
            ->select('st.*', 'fo.name as from_outlet_name', 'to.name as to_outlet_name', 'u.name as created_by_name')
            ->where('st.id', $id)
            ->first();

        if (!$transfer) {
            return response()->json(['status' => 'error', 'message' => 'Stock transfer not found.'], 404);
        }

        $lines = DB::table('stock_transfer_lines as stl')
            ->join('products as p', 'stl.product_id', '=', 'p.id')
            ->where('stl.transfer_id', $id)
            ->select('stl.*', 'p.name as product_name', 'p.sku')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => [
                'transfer' => $transfer,
                'lines' => $lines,
            ],
        ]);
    }

    public function update(Request $request, $id)
    {
        $transfer = DB::table('stock_transfers')->where('id', $id)->first();
        if (!$transfer) {
            return response()->json(['status' => 'error', 'message' => 'Stock transfer not found.'], 404);
        }
        if ($transfer->status !== 'dispatched') {
            return response()->json([
                'status' => 'error',
                'message' => "Transfer cannot be updated (status: {$transfer->status}).",
            ], 422);
        }

        $validated = $request->validate([
            'to_outlet_id' => 'nullable|integer|exists:outlets,id',
            'notes' => 'nullable|string|max:500',
        ]);

        if (isset($validated['to_outlet_id']) && (int) $validated['to_outlet_id'] === (int) $transfer->from_outlet_id) {
            return response()->json([
                'status' => 'error',
                'message' => 'Destination outlet must differ from source outlet.',
            ], 422);
        }

        DB::table('stock_transfers')->where('id', $id)->update([
            'to_outlet_id' => $validated['to_outlet_id'] ?? $transfer->to_outlet_id,
            'notes' => array_key_exists('notes', $validated) ? $validated['notes'] : $transfer->notes,
            'updated_at' => now(),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => "Stock transfer {$transfer->transfer_number} updated.",
        ]);
    }

    public function destroy(Request $request, $id)
    {
        return DB::transaction(function () use ($request, $id) {
            $transfer = DB::table('stock_transfers')->where('id', $id)->lockForUpdate()->first();
            if (!$transfer) {
                return response()->json(['status' => 'error', 'message' => 'Stock transfer not found.'], 404);
            }
            if ($transfer->status !== 'dispatched') {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Received stock transfers cannot be deleted.',
                ], 422);
            }

            $lines = DB::table('stock_transfer_lines')->where('transfer_id', $transfer->id)->get();
            $userId = $request->user()->id;

            foreach ($lines as $line) {
                $balance = DB::table('inventory_balances')
                    ->where('outlet_id', $transfer->from_outlet_id)
                    ->where('product_id', $line->product_id)
                    ->lockForUpdate()
                    ->first();

                if ($balance) {
                    $newOnHand = $balance->on_hand + $line->quantity;
                    DB::table('inventory_balances')->where('id', $balance->id)->update([
                        'on_hand' => $newOnHand,
                        'available' => $newOnHand - $balance->reserved,
                        'updated_at' => now(),
                    ]);
                }

                DB::table('inventory_movements')->insert([
                    'outlet_id' => $transfer->from_outlet_id,
                    'product_id' => $line->product_id,
                    'quantity_change' => $line->quantity,
                    'movement_type' => 'transfer',
                    'reference_type' => 'StockTransfer',
                    'reference_id' => $transfer->id,
                    'created_by' => $userId,
                    'notes' => "Cancelled {$transfer->transfer_number} (stock restored)",
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            DB::table('stock_transfer_lines')->where('transfer_id', $transfer->id)->delete();
            DB::table('stock_transfers')->where('id', $transfer->id)->delete();

            return response()->json([
                'status' => 'success',
                'message' => "Stock transfer {$transfer->transfer_number} cancelled and stock restored.",
            ]);
        });
    }
}
