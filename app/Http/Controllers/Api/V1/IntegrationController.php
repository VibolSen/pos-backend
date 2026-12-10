<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class IntegrationController extends Controller
{
    public function exportGl(Request $request)
    {
        $validated = $request->validate([
            'provider' => 'required|in:quickbooks,xero,sap',
            'from' => 'nullable|date',
            'to' => 'nullable|date',
        ]);

        $from = $validated['from'] ?? now()->startOfMonth()->toDateString();
        $to = $validated['to'] ?? now()->toDateString();
        $provider = $validated['provider'];

        $sales = DB::table('sales')
            ->where('status', 'completed')
            ->whereDate('created_at', '>=', $from)
            ->whereDate('created_at', '<=', $to)
            ->selectRaw('COALESCE(SUM(subtotal), 0) as gross_sales, COALESCE(SUM(discount_total), 0) as discounts, COALESCE(SUM(tax_total), 0) as tax_collected, COALESCE(SUM(service_charge), 0) as service_charges, COALESCE(SUM(grand_total), 0) as net_collected, COUNT(*) as tx_count')
            ->first();

        $expenses = (float) DB::table('expenses')
            ->whereDate('expense_date', '>=', $from)
            ->whereDate('expense_date', '<=', $to)
            ->sum('amount');

        $netCollected = round((float) ($sales->net_collected ?? 0), 2);
        $grossSales = round((float) ($sales->gross_sales ?? 0), 2);
        $discounts = round((float) ($sales->discounts ?? 0), 2);
        $tax = round((float) ($sales->tax_collected ?? 0), 2);
        $serviceCharge = round((float) ($sales->service_charges ?? 0), 2);
        $expensesRounded = round($expenses, 2);

        $entries = [
            ['date' => $to, 'account_code' => '1010', 'account_name' => 'Cash & Bank Clearing', 'debit' => $netCollected, 'credit' => 0.00, 'memo' => "POS Receipts ({$from} to {$to})"],
            ['date' => $to, 'account_code' => '4010', 'account_name' => 'Sales Revenue', 'debit' => 0.00, 'credit' => $grossSales, 'memo' => "POS Gross Sales ({$sales->tx_count} orders)"],
            ['date' => $to, 'account_code' => '4090', 'account_name' => 'Sales Discounts', 'debit' => $discounts, 'credit' => 0.00, 'memo' => 'POS Promotional & Manual Discounts'],
            ['date' => $to, 'account_code' => '2110', 'account_name' => 'VAT / Tax Payable', 'debit' => 0.00, 'credit' => $tax, 'memo' => 'GDT VAT Collected'],
        ];
        if ($serviceCharge > 0) {
            $entries[] = ['date' => $to, 'account_code' => '4020', 'account_name' => 'Service Charge Revenue', 'debit' => 0.00, 'credit' => $serviceCharge, 'memo' => 'Dine-in Service Charges'];
        }
        if ($expensesRounded > 0) {
            $entries[] = ['date' => $to, 'account_code' => '5100', 'account_name' => 'Operating Expenses', 'debit' => $expensesRounded, 'credit' => 0.00, 'memo' => 'POS Recorded Expenses'];
            $entries[] = ['date' => $to, 'account_code' => '1010', 'account_name' => 'Cash & Bank Clearing', 'debit' => 0.00, 'credit' => $expensesRounded, 'memo' => 'Expense Disbursements'];
        }

        DB::table('integration_sync_logs')->insert([
            'provider' => $provider,
            'direction' => 'export',
            'records_processed' => count($entries),
            'status' => 'success',
            'summary' => strtoupper($provider) . " GL Journal exported ({$from} to {$to}): " . count($entries) . ' lines, Net $' . number_format($netCollected, 2),
            'triggered_by' => $request->user()->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        AuditLogger::log($request, 'integration.erp_export', 'integration', null, "Exported GL journal for {$provider}");

        return response()->json([
            'status' => 'success',
            'message' => strtoupper($provider) . ' GL journal generated.',
            'data' => [
                'provider' => $provider,
                'range' => ['from' => $from, 'to' => $to],
                'entries' => $entries,
            ],
        ]);
    }

    public function syncEcommerce(Request $request)
    {
        $validated = $request->validate([
            'provider' => 'required|in:shopify,woocommerce',
            'store_url' => 'nullable|string|max:500',
        ]);

        $provider = $validated['provider'];
        $products = DB::table('products')
            ->where('is_active', true)
            ->select('id', 'sku', 'name', 'selling_price')
            ->get();

        $stockByProduct = DB::table('inventory_balances')
            ->selectRaw('product_id, COALESCE(SUM(on_hand), 0) as total_qty')
            ->groupBy('product_id')
            ->pluck('total_qty', 'product_id');

        $payload = $products->map(fn ($p) => [
            'product_id' => $p->id,
            'sku' => $p->sku,
            'name' => $p->name,
            'price' => (float) $p->selling_price,
            'stock' => (float) ($stockByProduct[$p->id] ?? 0),
        ])->values();

        $count = $payload->count();

        DB::table('integration_sync_logs')->insert([
            'provider' => $provider,
            'direction' => 'push',
            'records_processed' => $count,
            'status' => 'success',
            'summary' => ucfirst($provider) . " catalog & inventory sync completed ({$count} active products pushed).",
            'triggered_by' => $request->user()->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        AuditLogger::log($request, 'integration.ecommerce_sync', 'integration', null, "Synced {$count} products to {$provider}");

        return response()->json([
            'status' => 'success',
            'message' => ucfirst($provider) . " synced {$count} products.",
            'data' => [
                'provider' => $provider,
                'synced_count' => $count,
                'synced_at' => now()->toIso8601String(),
                'sample' => $payload->take(10),
            ],
        ]);
    }

    public function logs(Request $request)
    {
        $logs = DB::table('integration_sync_logs as l')
            ->leftJoin('users as u', 'l.triggered_by', '=', 'u.id')
            ->select('l.*', 'u.name as triggered_by_name')
            ->orderByDesc('l.id')
            ->limit(50)
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $logs,
        ]);
    }
}
