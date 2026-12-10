<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class FranchiseController extends Controller
{
    public function modules()
    {
        $settings = SettingsController::allSettings();

        return response()->json([
            'status' => 'success',
            'data' => [
                'tenant_plan' => $settings['tenant_plan'] ?? 'enterprise',
                'module_restaurant' => ($settings['module_restaurant'] ?? '1') === '1',
                'module_franchise' => ($settings['module_franchise'] ?? '1') === '1',
                'module_hrm' => ($settings['module_hrm'] ?? '1') === '1',
                'module_integrations' => ($settings['module_integrations'] ?? '1') === '1',
                'franchise_royalty_pct' => (float) ($settings['franchise_royalty_pct'] ?? 5),
            ],
        ]);
    }

    public function updateModules(Request $request)
    {
        $validated = $request->validate([
            'tenant_plan' => 'sometimes|in:starter,pro,enterprise',
            'module_restaurant' => 'sometimes|boolean',
            'module_franchise' => 'sometimes|boolean',
            'module_hrm' => 'sometimes|boolean',
            'module_integrations' => 'sometimes|boolean',
            'franchise_royalty_pct' => 'sometimes|numeric|min:0|max:100',
        ]);

        foreach ($validated as $key => $val) {
            $strVal = is_bool($val) ? ($val ? '1' : '0') : (string) $val;
            $exists = DB::table('settings')->where('key', $key)->exists();
            if ($exists) {
                DB::table('settings')->where('key', $key)->update(['value' => $strVal, 'updated_at' => now()]);
            } else {
                DB::table('settings')->insert(['key' => $key, 'value' => $strVal, 'created_at' => now(), 'updated_at' => now()]);
            }
        }

        AuditLogger::log($request, 'tenant.modules_updated', 'settings', null, 'Updated tenant plan and module toggles');

        return $this->modules();
    }

    public function royalties(Request $request)
    {
        $from = $request->query('from', now()->startOfMonth()->toDateString());
        $to = $request->query('to', now()->toDateString());
        $settings = SettingsController::allSettings();
        $royaltyPct = (float) ($settings['franchise_royalty_pct'] ?? 5);

        $outlets = DB::table('outlets')->orderBy('id')->get();
        $salesByOutlet = DB::table('sales')
            ->where('status', 'completed')
            ->whereDate('created_at', '>=', $from)
            ->whereDate('created_at', '<=', $to)
            ->selectRaw('outlet_id, COUNT(*) as orders_count, COALESCE(SUM(grand_total), 0) as gross_revenue')
            ->groupBy('outlet_id')
            ->get()
            ->keyBy('outlet_id');

        $rows = [];
        $totalRevenue = 0.0;
        $totalRoyalty = 0.0;

        foreach ($outlets as $outlet) {
            $stat = $salesByOutlet->get($outlet->id);
            $rev = round((float) ($stat->gross_revenue ?? 0), 2);
            $orders = (int) ($stat->orders_count ?? 0);
            $royalty = round($rev * ($royaltyPct / 100), 2);
            $totalRevenue += $rev;
            $totalRoyalty += $royalty;

            $rows[] = [
                'outlet_id' => $outlet->id,
                'outlet_name' => $outlet->name,
                'outlet_code' => $outlet->code ?? '',
                'orders_count' => $orders,
                'gross_revenue' => $rev,
                'royalty_pct' => $royaltyPct,
                'royalty_due' => $royalty,
            ];
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'range' => ['from' => $from, 'to' => $to],
                'royalty_pct' => $royaltyPct,
                'total_revenue' => round($totalRevenue, 2),
                'total_royalty_due' => round($totalRoyalty, 2),
                'outlets' => $rows,
            ],
        ]);
    }
}
