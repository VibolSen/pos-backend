<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    private function resolveOutletId(Request $request): int
    {
        $user = $request->user();
        if ($user && $user->role !== 'super_admin' && $user->outlet_id) {
            return (int) $user->outlet_id;
        }
        return (int) $request->query('outlet_id', $user->outlet_id ?? 1);
    }

    public function summary(Request $request)
    {
        $outletId = $this->resolveOutletId($request);

        $totalSales = (float) DB::table('sales')
            ->where('outlet_id', $outletId)
            ->where('status', 'completed')
            ->sum('grand_total');

        $totalSalesReturn = (float) DB::table('refunds as r')
            ->join('sales as s', 'r.sale_id', '=', 's.id')
            ->where('s.outlet_id', $outletId)
            ->sum('r.amount');

        $totalCostOfGoodsSold = (float) DB::table('sale_lines as sl')
            ->join('sales as s', 'sl.sale_id', '=', 's.id')
            ->join('products as p', 'sl.product_id', '=', 'p.id')
            ->where('s.outlet_id', $outletId)
            ->where('s.status', 'completed')
            ->selectRaw('COALESCE(SUM(sl.quantity * p.cost_price), 0) as cogs')
            ->value('cogs');

        $totalPurchase = (float) DB::table('inventory_movements')
            ->where('outlet_id', $outletId)
            ->where('movement_type', 'receive')
            ->selectRaw('COALESCE(SUM(quantity_change * COALESCE(unit_cost, 0)), 0) as total')
            ->value('total');

        $settings = SettingsController::allSettings();
        $defaultLowStock = (int) ($settings['low_stock_threshold'] ?? 10);

        $lowStockCount = DB::table('inventory_balances as ib')
            ->join('products as p', 'ib.product_id', '=', 'p.id')
            ->where('ib.outlet_id', $outletId)
            ->whereRaw('ib.on_hand <= COALESCE(NULLIF(p.min_reorder_point, 0), ?)', [$defaultLowStock])
            ->count();

        $ordersCount = DB::table('sales')
            ->where('outlet_id', $outletId)
            ->count();

        $customersCount = DB::table('customers')->where('is_active', true)->count();
        $suppliersCount = DB::table('suppliers')->where('is_active', true)->count();
        $totalExpenses = (float) DB::table('expenses')->where('outlet_id', $outletId)->sum('amount');
        $profit = max(0, $totalSales - $totalCostOfGoodsSold - $totalSalesReturn - $totalExpenses);

        return response()->json([
            'status' => 'success',
            'data' => [
                'metrics' => [
                    'total_sales' => $totalSales,
                    'total_sales_change' => 'Live',
                    'total_sales_return' => $totalSalesReturn,
                    'total_sales_return_change' => 'Live',
                    'total_purchase' => $totalPurchase,
                    'total_purchase_change' => 'Live',
                    'total_purchase_return' => 0,
                    'total_purchase_return_change' => '0%',
                    'profit' => $profit,
                    'profit_change' => 'Gross',
                    'invoice_due' => 0,
                    'invoice_due_change' => '0%',
                    'total_expenses' => $totalExpenses,
                    'total_expenses_change' => 'Live',
                    'total_payment_returns' => $totalSalesReturn,
                    'total_payment_returns_change' => 'Live',
                ],
                'counts' => [
                    'low_stock' => $lowStockCount,
                    'suppliers' => $suppliersCount,
                    'customers' => $customersCount,
                    'orders' => $ordersCount,
                ],
            ],
        ]);
    }

    public function widgets(Request $request)
    {
        $outletId = $this->resolveOutletId($request);

        $topSelling = DB::table('sale_lines as sl')
            ->join('sales as s', 'sl.sale_id', '=', 's.id')
            ->join('products as p', 'sl.product_id', '=', 'p.id')
            ->where('s.outlet_id', $outletId)
            ->where('s.status', 'completed')
            ->select(
                'p.id',
                'p.name',
                'p.sku',
                'p.selling_price as price',
                'p.image_url',
                DB::raw('SUM(sl.quantity) as sales_count'),
                DB::raw('SUM(sl.subtotal) as total_revenue')
            )
            ->groupBy('p.id', 'p.name', 'p.sku', 'p.selling_price', 'p.image_url')
            ->orderByDesc('sales_count')
            ->limit(5)
            ->get();

        $settings = SettingsController::allSettings();
        $defaultLowStock = (int) ($settings['low_stock_threshold'] ?? 10);

        $lowStockProducts = DB::table('inventory_balances as ib')
            ->join('products as p', 'ib.product_id', '=', 'p.id')
            ->where('ib.outlet_id', $outletId)
            ->whereRaw('ib.on_hand <= COALESCE(NULLIF(p.min_reorder_point, 0), ?)', [$defaultLowStock])
            ->select('p.id', 'p.name', 'p.sku', 'ib.on_hand as in_stock')
            ->orderBy('ib.on_hand', 'asc')
            ->limit(5)
            ->get();

        $recentSales = DB::table('sales as s')
            ->join('users as u', 's.user_id', '=', 'u.id')
            ->where('s.outlet_id', $outletId)
            ->select('s.id', 's.receipt_number', 'u.name as customer', 's.grand_total', 's.status', 's.created_at')
            ->orderByDesc('s.id')
            ->limit(5)
            ->get();

        $topCustomers = DB::table('customers')
            ->where('is_active', true)
            ->orderByDesc('total_spent')
            ->limit(5)
            ->get()
            ->map(fn ($c) => [
                'name' => $c->name,
                'country' => $c->address ?? 'Local',
                'orders' => $c->loyalty_points,
                'spent' => (float) $c->total_spent,
            ]);

        return response()->json([
            'status' => 'success',
            'data' => [
                'top_selling' => $topSelling,
                'low_stock' => $lowStockProducts,
                'recent_sales' => $recentSales,
                'top_customers' => $topCustomers,
            ],
        ]);
    }

    public function charts(Request $request)
    {
        $outletId = $this->resolveOutletId($request);
        $months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

        $salesRows = DB::table('sales')
            ->where('outlet_id', $outletId)
            ->where('status', 'completed')
            ->select('grand_total', 'created_at')
            ->get();

        $receiveRows = DB::table('inventory_movements')
            ->where('outlet_id', $outletId)
            ->where('movement_type', 'receive')
            ->select('quantity_change', 'unit_cost', 'created_at')
            ->get();

        $monthlySales = array_fill(1, 12, 0.0);
        foreach ($salesRows as $row) {
            $m = (int) date('n', strtotime((string) $row->created_at));
            $monthlySales[$m] += (float) $row->grand_total;
        }

        $monthlyPurchases = array_fill(1, 12, 0.0);
        foreach ($receiveRows as $row) {
            $m = (int) date('n', strtotime((string) $row->created_at));
            $monthlyPurchases[$m] += (float) $row->quantity_change * (float) ($row->unit_cost ?? 0);
        }

        $salesPurchasesChart = [];
        $salesStatics = [];
        foreach ($months as $idx => $label) {
            $m = $idx + 1;
            $sVal = round($monthlySales[$m], 2);
            $pVal = round($monthlyPurchases[$m], 2);
            $salesPurchasesChart[] = [
                'month' => $label,
                'purchases' => $pVal,
                'sales' => $sVal,
            ];
            $salesStatics[] = [
                'month' => $label,
                'revenue' => $sVal,
                'expense' => $pVal > 0 ? -$pVal : 0,
            ];
        }

        $catTotals = DB::table('sale_lines as sl')
            ->join('sales as s', 'sl.sale_id', '=', 's.id')
            ->join('products as p', 'sl.product_id', '=', 'p.id')
            ->leftJoin('categories as c', 'p.category_id', '=', 'c.id')
            ->where('s.outlet_id', $outletId)
            ->where('s.status', 'completed')
            ->selectRaw("COALESCE(c.name, 'Uncategorized') as name, SUM(sl.quantity) as sales")
            ->groupBy('c.name')
            ->orderByDesc('sales')
            ->limit(5)
            ->get();

        $totalUnits = max(1, (float) $catTotals->sum('sales'));
        $topCategories = $catTotals->map(fn ($row) => [
            'name' => $row->name,
            'percentage' => (int) round(((float) $row->sales / $totalUnits) * 100),
            'sales' => (int) $row->sales,
        ]);

        return response()->json([
            'status' => 'success',
            'data' => [
                'sales_purchases' => $salesPurchasesChart,
                'sales_statics' => $salesStatics,
                'top_categories' => $topCategories,
            ],
        ]);
    }
}
