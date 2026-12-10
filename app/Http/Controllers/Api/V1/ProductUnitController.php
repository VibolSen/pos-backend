<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ProductUnitController extends Controller
{
    public function index(Request $request)
    {
        $query = DB::table('product_units as pu')
            ->join('products as p', 'pu.product_id', '=', 'p.id')
            ->select(
                'pu.*',
                'p.name as product_name',
                'p.sku as product_sku',
                'p.selling_price as base_price'
            );

        if ($request->filled('product_id')) {
            $query->where('pu.product_id', (int) $request->product_id);
        }

        if ($request->filled('q')) {
            $q = $request->q;
            $query->where(function ($sub) use ($q) {
                $sub->where('pu.unit_name', 'like', "%{$q}%")
                    ->orWhere('pu.barcode', 'like', "%{$q}%")
                    ->orWhere('p.name', 'like', "%{$q}%")
                    ->orWhere('p.sku', 'like', "%{$q}%");
            });
        }

        $units = $query
            ->orderBy('p.name')
            ->orderBy('pu.conversion_factor')
            ->limit(300)
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $units,
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'product_id' => 'required|integer|exists:products,id',
            'unit_name' => 'required|string|max:64',
            'conversion_factor' => 'required|integer|min:1|max:100000',
            'selling_price' => 'required|numeric|min:0',
            'cost_price' => 'nullable|numeric|min:0',
            'barcode' => 'nullable|string|max:100|unique:product_units,barcode',
            'is_default' => 'nullable|boolean',
            'is_active' => 'nullable|boolean',
        ]);

        $now = now();
        $isDefault = (bool) ($validated['is_default'] ?? false);

        $id = DB::transaction(function () use ($validated, $isDefault, $now) {
            if ($isDefault) {
                DB::table('product_units')
                    ->where('product_id', $validated['product_id'])
                    ->update(['is_default' => false, 'updated_at' => $now]);
            }

            return DB::table('product_units')->insertGetId([
                'product_id' => $validated['product_id'],
                'unit_name' => trim($validated['unit_name']),
                'conversion_factor' => (int) $validated['conversion_factor'],
                'selling_price' => round((float) $validated['selling_price'], 2),
                'cost_price' => isset($validated['cost_price']) ? round((float) $validated['cost_price'], 2) : null,
                'barcode' => !empty($validated['barcode']) ? trim($validated['barcode']) : null,
                'is_default' => $isDefault,
                'is_active' => array_key_exists('is_active', $validated) ? (bool) $validated['is_active'] : true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        });

        AuditLogger::log($request, 'inventory.unit_created', 'product_unit', $id, "Created unit {$validated['unit_name']} (×{$validated['conversion_factor']})");

        return response()->json([
            'status' => 'success',
            'message' => 'Product unit created.',
            'data' => DB::table('product_units')->where('id', $id)->first(),
        ], 201);
    }

    public function update(Request $request, $id)
    {
        $unit = DB::table('product_units')->where('id', $id)->first();
        if (!$unit) {
            return response()->json(['status' => 'error', 'message' => 'Product unit not found.'], 404);
        }

        $validated = $request->validate([
            'unit_name' => 'sometimes|required|string|max:64',
            'conversion_factor' => 'sometimes|required|integer|min:1|max:100000',
            'selling_price' => 'sometimes|required|numeric|min:0',
            'cost_price' => 'nullable|numeric|min:0',
            'barcode' => "nullable|string|max:100|unique:product_units,barcode,{$id}",
            'is_default' => 'nullable|boolean',
            'is_active' => 'nullable|boolean',
        ]);

        $now = now();
        DB::transaction(function () use ($unit, $validated, $id, $now) {
            if (!empty($validated['is_default'])) {
                DB::table('product_units')
                    ->where('product_id', $unit->product_id)
                    ->where('id', '!=', $id)
                    ->update(['is_default' => false, 'updated_at' => $now]);
            }

            $update = ['updated_at' => $now];
            if (isset($validated['unit_name'])) $update['unit_name'] = trim($validated['unit_name']);
            if (isset($validated['conversion_factor'])) $update['conversion_factor'] = (int) $validated['conversion_factor'];
            if (isset($validated['selling_price'])) $update['selling_price'] = round((float) $validated['selling_price'], 2);
            if (array_key_exists('cost_price', $validated)) $update['cost_price'] = $validated['cost_price'] !== null ? round((float) $validated['cost_price'], 2) : null;
            if (array_key_exists('barcode', $validated)) $update['barcode'] = !empty($validated['barcode']) ? trim($validated['barcode']) : null;
            if (array_key_exists('is_default', $validated)) $update['is_default'] = (bool) $validated['is_default'];
            if (array_key_exists('is_active', $validated)) $update['is_active'] = (bool) $validated['is_active'];

            DB::table('product_units')->where('id', $id)->update($update);
        });

        AuditLogger::log($request, 'inventory.unit_updated', 'product_unit', (int) $id, "Updated unit #{$id}");

        return response()->json([
            'status' => 'success',
            'message' => 'Product unit updated.',
            'data' => DB::table('product_units')->where('id', $id)->first(),
        ]);
    }

    public function destroy(Request $request, $id)
    {
        $unit = DB::table('product_units')->where('id', $id)->first();
        if (!$unit) {
            return response()->json(['status' => 'error', 'message' => 'Product unit not found.'], 404);
        }

        DB::table('product_units')->where('id', $id)->delete();
        AuditLogger::log($request, 'inventory.unit_deleted', 'product_unit', (int) $id, "Deleted unit {$unit->unit_name}");

        return response()->json([
            'status' => 'success',
            'message' => 'Product unit deleted.',
        ]);
    }
}
