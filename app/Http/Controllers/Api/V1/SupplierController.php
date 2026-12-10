<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SupplierController extends Controller
{
    public function index(Request $request)
    {
        $search = $request->query('q');

        $query = DB::table('suppliers');

        if (!empty($search)) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('contact_name', 'like', "%{$search}%")
                  ->orWhere('phone', 'like', "%{$search}%")
                  ->orWhere('email', 'like', "%{$search}%")
                  ->orWhere('code', 'like', "%{$search}%");
            });
        }

        $suppliers = $query->orderBy('name', 'asc')->get();

        return response()->json([
            'status' => 'success',
            'data' => $suppliers,
        ]);
    }

    public function show($id)
    {
        $supplier = DB::table('suppliers')->where('id', $id)->first();
        if (!$supplier) {
            return response()->json(['status' => 'error', 'message' => 'Supplier not found.'], 404);
        }

        $purchaseOrders = DB::table('purchase_orders as po')
            ->leftJoin('outlets as o', 'po.outlet_id', '=', 'o.id')
            ->where('po.supplier_id', $id)
            ->select('po.*', 'o.name as outlet_name')
            ->orderByDesc('po.id')
            ->limit(25)
            ->get();

        $totalPoSpend = round((float) DB::table('purchase_orders')
            ->where('supplier_id', $id)
            ->where('status', '!=', 'cancelled')
            ->sum('total_amount'), 2);

        return response()->json([
            'status' => 'success',
            'data' => [
                'supplier' => $supplier,
                'total_po_spend' => $totalPoSpend,
                'purchase_orders' => $purchaseOrders,
            ],
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'contact_name' => 'nullable|string|max:255',
            'email' => 'nullable|email|max:255',
            'phone' => 'nullable|string|max:50',
            'address' => 'nullable|string|max:500',
        ]);

        $code = 'SUP-' . strtoupper(substr(uniqid(), -6));

        $id = DB::table('suppliers')->insertGetId([
            'name' => $validated['name'],
            'code' => $code,
            'contact_name' => $validated['contact_name'] ?? null,
            'email' => $validated['email'] ?? null,
            'phone' => $validated['phone'] ?? null,
            'address' => $validated['address'] ?? null,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Supplier created successfully.',
            'data' => ['id' => $id],
        ], 201);
    }

    public function update(Request $request, $id)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'contact_name' => 'nullable|string|max:255',
            'email' => 'nullable|email|max:255',
            'phone' => 'nullable|string|max:50',
            'address' => 'nullable|string|max:500',
        ]);

        DB::table('suppliers')->where('id', $id)->update([
            'name' => $validated['name'],
            'contact_name' => $validated['contact_name'] ?? null,
            'email' => $validated['email'] ?? null,
            'phone' => $validated['phone'] ?? null,
            'address' => $validated['address'] ?? null,
            'updated_at' => now(),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Supplier profile updated successfully.',
        ]);
    }

    public function destroy($id)
    {
        DB::table('suppliers')->where('id', $id)->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Supplier profile deleted.',
        ]);
    }
}
