<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class BatchController extends Controller
{
    public function index(Request $request)
    {
        $query = DB::table('product_batches as pb')
            ->join('products as p', 'pb.product_id', '=', 'p.id')
            ->leftJoin('outlets as o', 'pb.outlet_id', '=', 'o.id')
            ->select(
                'pb.*',
                'p.name as product_name',
                'p.sku',
                'o.name as outlet_name'
            );

        if ($request->filled('outlet_id')) {
            $query->where('pb.outlet_id', (int) $request->outlet_id);
        }
        if ($request->filled('product_id')) {
            $query->where('pb.product_id', (int) $request->product_id);
        }
        if ($request->filled('status')) {
            $query->where('pb.status', $request->status);
        }
        if ($request->filled('q')) {
            $q = $request->q;
            $query->where(function ($sub) use ($q) {
                $sub->where('pb.batch_number', 'like', "%{$q}%")
                    ->orWhere('pb.lot_number', 'like', "%{$q}%")
                    ->orWhere('pb.serial_number', 'like', "%{$q}%")
                    ->orWhere('p.name', 'like', "%{$q}%")
                    ->orWhere('p.sku', 'like', "%{$q}%");
            });
        }

        $rows = $query->orderByDesc('pb.id')->limit(200)->get();

        return response()->json([
            'status' => 'success',
            'data' => $rows,
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'outlet_id' => 'nullable|integer|exists:outlets,id',
            'product_id' => 'required|integer|exists:products,id',
            'batch_number' => 'required|string|max:100',
            'lot_number' => 'nullable|string|max:100',
            'serial_number' => 'nullable|string|max:120',
            'quantity' => 'required|integer|min:1',
            'unit_cost' => 'nullable|numeric|min:0',
            'manufactured_date' => 'nullable|date',
            'expiry_date' => 'nullable|date',
            'notes' => 'nullable|string',
        ]);

        $outletId = (int) ($validated['outlet_id'] ?? $request->user()?->outlet_id ?? 1);
        $now = now();

        $id = DB::transaction(function () use ($validated, $outletId, $now, $request) {
            $batchId = DB::table('product_batches')->insertGetId([
                'outlet_id' => $outletId,
                'product_id' => $validated['product_id'],
                'batch_number' => $validated['batch_number'],
                'lot_number' => $validated['lot_number'] ?? null,
                'serial_number' => $validated['serial_number'] ?? null,
                'quantity' => $validated['quantity'],
                'unit_cost' => $validated['unit_cost'] ?? 0,
                'manufactured_date' => $validated['manufactured_date'] ?? null,
                'expiry_date' => $validated['expiry_date'] ?? null,
                'status' => 'active',
                'notes' => $validated['notes'] ?? null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            if (!empty($validated['expiry_date'])) {
                DB::table('products')
                    ->where('id', $validated['product_id'])
                    ->whereNull('expiry_date')
                    ->update(['expiry_date' => $validated['expiry_date'], 'updated_at' => $now]);
            }

            AuditLogger::log($request, 'inventory.batch_created', 'product_batch', $batchId, "Created batch {$validated['batch_number']}");

            return $batchId;
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Product batch recorded.',
            'data' => DB::table('product_batches')->where('id', $id)->first(),
        ], 201);
    }

    public function update(Request $request, $id)
    {
        $batch = DB::table('product_batches')->where('id', $id)->first();
        if (!$batch) {
            return response()->json(['status' => 'error', 'message' => 'Batch not found.'], 404);
        }

        $validated = $request->validate([
            'outlet_id' => 'nullable|integer|exists:outlets,id',
            'batch_number' => 'nullable|string|max:100',
            'lot_number' => 'nullable|string|max:100',
            'serial_number' => 'nullable|string|max:120',
            'quantity' => 'nullable|integer|min:0',
            'unit_cost' => 'nullable|numeric|min:0',
            'manufactured_date' => 'nullable|date',
            'status' => 'nullable|in:active,depleted,expired,recalled',
            'expiry_date' => 'nullable|date',
            'notes' => 'nullable|string',
        ]);

        $update = array_filter($validated, fn ($v) => $v !== null);
        $update['updated_at'] = now();

        DB::table('product_batches')->where('id', $id)->update($update);

        AuditLogger::log($request, 'inventory.batch_updated', 'product_batch', (int) $id, "Updated batch {$batch->batch_number}");

        return response()->json([
            'status' => 'success',
            'message' => 'Batch updated.',
            'data' => DB::table('product_batches')->where('id', $id)->first(),
        ]);
    }

    public function destroy(Request $request, $id)
    {
        $batch = DB::table('product_batches')->where('id', $id)->first();
        if (!$batch) {
            return response()->json(['status' => 'error', 'message' => 'Batch not found.'], 404);
        }

        DB::table('product_batches')->where('id', $id)->delete();
        AuditLogger::log($request, 'inventory.batch_deleted', 'product_batch', (int) $id, "Deleted batch {$batch->batch_number}");

        return response()->json([
            'status' => 'success',
            'message' => 'Batch deleted.',
        ]);
    }
}
