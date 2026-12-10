<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class OutletController extends Controller
{
    public function index(Request $request)
    {
        $search = $request->query('q');

        $query = DB::table('outlets as o');

        if (!empty($search)) {
            $query->where('o.name', 'like', "%{$search}%")
                  ->orWhere('o.code', 'like', "%{$search}%");
        }

        $outlets = $query->select(
                'o.id',
                'o.name',
                'o.code',
                'o.address',
                'o.phone',
                'o.receipt_header',
                'o.receipt_footer',
                'o.is_active',
                'o.created_at',
                DB::raw('(SELECT COUNT(*) FROM users WHERE outlet_id = o.id) as staff_count'),
                DB::raw('(SELECT COUNT(*) FROM registers WHERE outlet_id = o.id) as registers_count')
            )
            ->orderBy('o.id', 'asc')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $outlets,
        ]);
    }

    public function show($id)
    {
        $outlet = DB::table('outlets as o')
            ->where('o.id', $id)
            ->select(
                'o.*',
                DB::raw('(SELECT COUNT(*) FROM users WHERE outlet_id = o.id) as staff_count'),
                DB::raw('(SELECT COUNT(*) FROM registers WHERE outlet_id = o.id) as registers_count')
            )
            ->first();

        if (!$outlet) {
            return response()->json(['status' => 'error', 'message' => 'Outlet not found.'], 404);
        }

        $staff = DB::table('users')
            ->where('outlet_id', $id)
            ->select('id', 'name', 'email', 'role', 'is_active')
            ->orderBy('name')
            ->get();

        $employees = DB::table('employees as e')
            ->leftJoin('departments as d', 'e.department_id', '=', 'd.id')
            ->where('e.outlet_id', $id)
            ->select('e.id', 'e.employee_code', 'e.first_name', 'e.last_name', 'e.designation', 'e.employment_type', 'e.is_active', 'd.name as department_name')
            ->orderBy('e.id', 'desc')
            ->get()
            ->map(function ($emp) {
                $emp->full_name = trim($emp->first_name . ' ' . $emp->last_name);
                return $emp;
            });

        $totalSales = round((float) DB::table('sales')
            ->where('outlet_id', $id)
            ->where('status', 'completed')
            ->sum('grand_total'), 2);

        $lowStockCount = (int) DB::table('inventory_balances')
            ->where('outlet_id', $id)
            ->where('on_hand', '<=', 5)
            ->count();

        return response()->json([
            'status' => 'success',
            'data' => [
                'outlet' => $outlet,
                'summary' => [
                    'total_sales' => $totalSales,
                    'low_stock_count' => $lowStockCount,
                ],
                'staff' => $staff,
                'employees' => $employees,
            ],
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'code' => 'required|string|max:50|unique:outlets,code',
            'phone' => 'nullable|string|max:50',
            'address' => 'nullable|string|max:500',
            'receipt_header' => 'nullable|string|max:255',
            'receipt_footer' => 'nullable|string|max:255',
        ]);

        $id = DB::table('outlets')->insertGetId([
            'name' => $validated['name'],
            'code' => $validated['code'],
            'phone' => $validated['phone'] ?? null,
            'address' => $validated['address'] ?? null,
            'receipt_header' => $validated['receipt_header'] ?? 'Thank you for shopping!',
            'receipt_footer' => $validated['receipt_footer'] ?? 'Please come again!',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Store outlet created successfully.',
            'data' => ['id' => $id],
        ], 201);
    }

    public function update(Request $request, $id)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'phone' => 'nullable|string|max:50',
            'address' => 'nullable|string|max:500',
            'receipt_header' => 'nullable|string|max:255',
            'receipt_footer' => 'nullable|string|max:255',
        ]);

        DB::table('outlets')->where('id', $id)->update([
            'name' => $validated['name'],
            'phone' => $validated['phone'] ?? null,
            'address' => $validated['address'] ?? null,
            'receipt_header' => $validated['receipt_header'] ?? null,
            'receipt_footer' => $validated['receipt_footer'] ?? null,
            'updated_at' => now(),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Store outlet updated successfully.',
        ]);
    }

    public function destroy($id)
    {
        DB::table('outlets')->where('id', $id)->update([
            'is_active' => false,
            'updated_at' => now(),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Store outlet deactivated.',
        ]);
    }
}
