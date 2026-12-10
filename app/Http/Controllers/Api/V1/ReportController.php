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

    /**
     * GET /api/v1/reports/leaderboard
     * Gamified staff performance leaderboard & achievement badges.
     */
    public function leaderboard(Request $request)
    {
        $from = $request->query('from', now()->startOfMonth()->toDateString());
        $to = $request->query('to', now()->toDateString());
        $outletId = $request->query('outlet_id');

        $query = DB::table('sales as s')
            ->join('users as u', 's.user_id', '=', 'u.id')
            ->where('s.status', 'completed')
            ->whereDate('s.created_at', '>=', $from)
            ->whereDate('s.created_at', '<=', $to);

        if ($outletId) {
            $query->where('s.outlet_id', (int) $outletId);
        }

        $rows = $query
            ->selectRaw('u.id as user_id, u.name, u.role, COUNT(*) as orders_count, SUM(s.grand_total) as total_sales, AVG(s.grand_total) as avg_ticket')
            ->groupBy('u.id', 'u.name', 'u.role')
            ->orderByDesc('total_sales')
            ->limit(15)
            ->get()
            ->values()
            ->map(function ($row, $index) {
                $orders = (int) $row->orders_count;
                $sales = round((float) $row->total_sales, 2);
                $avg = round((float) $row->avg_ticket, 2);
                $badges = [];
                if ($index === 0 && $sales > 0) {
                    $badges[] = 'Top Seller';
                }
                if ($orders >= 10) {
                    $badges[] = 'Speed Star';
                }
                if ($avg >= 20) {
                    $badges[] = 'High Ticket';
                }
                if ($sales >= 100) {
                    $badges[] = 'Century Club';
                }

                return [
                    'rank' => $index + 1,
                    'user_id' => (int) $row->user_id,
                    'name' => $row->name,
                    'role' => $row->role,
                    'orders_count' => $orders,
                    'total_sales' => $sales,
                    'avg_ticket' => $avg,
                    'badges' => $badges,
                ];
            });

        return response()->json([
            'status' => 'success',
            'data' => [
                'range' => ['from' => $from, 'to' => $to],
                'leaders' => $rows,
            ],
        ]);
    }

    /**
     * GET /api/v1/reports/reason-codes
     * Staff reason-code analytics for manual discounts, voids, and refunds.
     */
    public function reasonCodes(Request $request)
    {
        $from = $request->query('from', now()->startOfMonth()->toDateString());
        $to = $request->query('to', now()->toDateString());
        $outletId = $request->query('outlet_id');

        $discountQuery = DB::table('sales as s')
            ->leftJoin('users as u', 's.user_id', '=', 'u.id')
            ->where('s.discount_total', '>', 0)
            ->whereDate('s.created_at', '>=', $from)
            ->whereDate('s.created_at', '<=', $to);

        if ($outletId) {
            $discountQuery->where('s.outlet_id', (int) $outletId);
        }

        $discountRows = $discountQuery
            ->selectRaw("s.user_id, COALESCE(u.name, 'Unknown') as staff_name, COALESCE(NULLIF(s.discount_reason, ''), 'Unspecified') as reason, COUNT(*) as count, COALESCE(SUM(s.discount_total), 0) as total_amount")
            ->groupBy('s.user_id', 'u.name', 's.discount_reason')
            ->orderByDesc('total_amount')
            ->get();

        $voidRefundQuery = DB::table('audit_logs as a')
            ->leftJoin('users as u', 'a.user_id', '=', 'u.id')
            ->whereIn('a.action', ['sale.voided', 'sale.refunded', 'sale.cancelled'])
            ->whereDate('a.created_at', '>=', $from)
            ->whereDate('a.created_at', '<=', $to);

        $voidRefundRows = $voidRefundQuery
            ->selectRaw("a.user_id, COALESCE(u.name, 'System') as staff_name, a.action, a.new_values")
            ->orderByDesc('a.id')
            ->limit(200)
            ->get()
            ->groupBy(function ($row) {
                $decoded = $row->new_values ? json_decode($row->new_values, true) : null;
                $reason = is_array($decoded) && !empty($decoded['description']) ? $decoded['description'] : 'Unspecified';
                return ($row->user_id ?? 0) . '|' . $row->action . '|' . $reason;
            })
            ->map(function ($group) {
                $first = $group->first();
                $decoded = $first->new_values ? json_decode($first->new_values, true) : null;
                $reason = is_array($decoded) && !empty($decoded['description']) ? $decoded['description'] : 'Unspecified';
                return (object) [
                    'user_id' => $first->user_id,
                    'staff_name' => $first->staff_name,
                    'action' => $first->action,
                    'reason' => $reason,
                    'count' => $group->count(),
                ];
            })
            ->values();

        // Aggregate per staff member
        $staffMap = [];
        foreach ($discountRows as $row) {
            $key = $row->user_id ?? 0;
            if (!isset($staffMap[$key])) {
                $staffMap[$key] = [
                    'user_id' => $row->user_id,
                    'staff_name' => $row->staff_name,
                    'discount_count' => 0,
                    'discount_total' => 0.0,
                    'void_count' => 0,
                    'refund_count' => 0,
                ];
            }
            $staffMap[$key]['discount_count'] += (int) $row->count;
            $staffMap[$key]['discount_total'] += round((float) $row->total_amount, 2);
        }

        foreach ($voidRefundRows as $row) {
            $key = $row->user_id ?? 0;
            if (!isset($staffMap[$key])) {
                $staffMap[$key] = [
                    'user_id' => $row->user_id,
                    'staff_name' => $row->staff_name,
                    'discount_count' => 0,
                    'discount_total' => 0.0,
                    'void_count' => 0,
                    'refund_count' => 0,
                ];
            }
            if ($row->action === 'sale.refunded') {
                $staffMap[$key]['refund_count'] += (int) $row->count;
            } else {
                $staffMap[$key]['void_count'] += (int) $row->count;
            }
        }

        $byStaff = array_values(array_map(function ($item) {
            $item['total_incidents'] = $item['discount_count'] + $item['void_count'] + $item['refund_count'];
            return $item;
        }, $staffMap));

        usort($byStaff, fn ($a, $b) => $b['total_incidents'] <=> $a['total_incidents']);

        return response()->json([
            'status' => 'success',
            'data' => [
                'range' => ['from' => $from, 'to' => $to],
                'discount_reasons' => $discountRows,
                'void_refund_reasons' => $voidRefundRows,
                'by_staff' => $byStaff,
            ],
        ]);
    }
}
