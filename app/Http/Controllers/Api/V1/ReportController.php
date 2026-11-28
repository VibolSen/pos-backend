<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ReportController extends Controller
{
    public function financial(Request $request)
    {
        $from = $request->input('from', now()->startOfMonth()->toDateString());
        $to = $request->input('to', now()->toDateString());
        $outletId = $request->input('outlet_id');

        $baseSales = DB::table('sales')
            ->whereDate('created_at', '>=', $from)
            ->whereDate('created_at', '<=', $to);

        if ($outletId) {
            $baseSales->where('outlet_id', $outletId);
        }

        $summaryRow = (clone $baseSales)
            ->selectRaw("
                COUNT(CASE WHEN status = 'completed' THEN 1 END) as orders_count,
                COALESCE(SUM(CASE WHEN status = 'completed' THEN subtotal ELSE 0 END), 0) as gross_sales,
                COALESCE(SUM(CASE WHEN status = 'completed' THEN discount_total ELSE 0 END), 0) as discount_total,
                COALESCE(SUM(CASE WHEN status = 'completed' THEN tax_total ELSE 0 END), 0) as tax_total,
                COALESCE(SUM(CASE WHEN status = 'completed' THEN grand_total ELSE 0 END), 0) as net_sales,
                COALESCE(SUM(CASE WHEN status IN ('refunded', 'cancelled') THEN grand_total ELSE 0 END), 0) as refunds_total
            ")
            ->first();

        $cogsQuery = DB::table('sale_lines as sl')
            ->join('sales as s', 'sl.sale_id', '=', 's.id')
            ->join('products as p', 'sl.product_id', '=', 'p.id')
            ->where('s.status', 'completed')
            ->whereDate('s.created_at', '>=', $from)
            ->whereDate('s.created_at', '<=', $to);
        if ($outletId) {
            $cogsQuery->where('s.outlet_id', $outletId);
        }
        $cogs = (float) ($cogsQuery->selectRaw('COALESCE(SUM(sl.quantity * p.cost_price), 0) as cogs')->value('cogs') ?? 0);

        $netSales = (float) ($summaryRow->net_sales ?? 0);
        $grossProfit = $netSales - $cogs;

        $expensesQuery = DB::table('expenses')
            ->whereDate('expense_date', '>=', $from)
            ->whereDate('expense_date', '<=', $to);
        if ($outletId) {
            $expensesQuery->where('outlet_id', $outletId);
        }
        $expensesTotal = (float) ($expensesQuery->sum('amount') ?? 0);
        $netProfit = $grossProfit - $expensesTotal;

        $byTenderQuery = DB::table('payments as p')
            ->join('sales as s', 'p.sale_id', '=', 's.id')
            ->where('s.status', 'completed')
            ->where('p.status', 'paid')
            ->whereDate('s.created_at', '>=', $from)
            ->whereDate('s.created_at', '<=', $to);
        if ($outletId) {
            $byTenderQuery->where('s.outlet_id', $outletId);
        }
        $byTender = $byTenderQuery
            ->select('p.tender_type', DB::raw('COUNT(*) as tx_count'), DB::raw('SUM(p.amount) as total'))
            ->groupBy('p.tender_type')
            ->get();

        $byCategoryQuery = DB::table('sale_lines as sl')
            ->join('sales as s', 'sl.sale_id', '=', 's.id')
            ->join('products as p', 'sl.product_id', '=', 'p.id')
            ->leftJoin('categories as c', 'p.category_id', '=', 'c.id')
            ->where('s.status', 'completed')
            ->whereDate('s.created_at', '>=', $from)
            ->whereDate('s.created_at', '<=', $to);
        if ($outletId) {
            $byCategoryQuery->where('s.outlet_id', $outletId);
        }
        $byCategory = $byCategoryQuery
            ->selectRaw("COALESCE(c.name, 'Uncategorized') as category_name, SUM(sl.quantity) as units_sold, SUM(sl.subtotal) as revenue")
            ->groupBy('c.name')
            ->orderByDesc('revenue')
            ->get();

        $byCashierQuery = DB::table('sales as s')
            ->leftJoin('users as u', 's.user_id', '=', 'u.id')
            ->where('s.status', 'completed')
            ->whereDate('s.created_at', '>=', $from)
            ->whereDate('s.created_at', '<=', $to);
        if ($outletId) {
            $byCashierQuery->where('s.outlet_id', $outletId);
        }
        $byCashier = $byCashierQuery
            ->selectRaw("COALESCE(u.name, 'Unknown') as cashier_name, COUNT(*) as orders_count, SUM(s.grand_total) as net_sales")
            ->groupBy('u.name')
            ->orderByDesc('net_sales')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => [
                'range' => ['from' => $from, 'to' => $to],
                'summary' => [
                    'orders_count' => (int) ($summaryRow->orders_count ?? 0),
                    'gross_sales' => (float) ($summaryRow->gross_sales ?? 0),
                    'discount_total' => (float) ($summaryRow->discount_total ?? 0),
                    'tax_total' => (float) ($summaryRow->tax_total ?? 0),
                    'net_sales' => $netSales,
                    'cogs' => $cogs,
                    'gross_profit' => $grossProfit,
                    'expenses_total' => $expensesTotal,
                    'net_profit' => $netProfit,
                    'refunds_total' => (float) ($summaryRow->refunds_total ?? 0),
                ],
                'by_tender' => $byTender,
                'by_category' => $byCategory,
                'by_cashier' => $byCashier,
            ],
        ]);
    }
}
