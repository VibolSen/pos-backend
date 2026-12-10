<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ShiftController extends Controller
{
    public function index(Request $request)
    {
        $query = DB::table('shifts as sh')
            ->leftJoin('users as u', 'sh.user_id', '=', 'u.id')
            ->leftJoin('outlets as o', 'sh.outlet_id', '=', 'o.id')
            ->select(
                'sh.*',
                'u.name as cashier_name',
                'o.name as outlet_name'
            );

        if ($request->filled('outlet_id')) {
            $query->where('sh.outlet_id', $request->outlet_id);
        }

        if ($request->filled('status')) {
            $query->where('sh.status', $request->status);
        }

        if ($request->filled('q')) {
            $q = $request->q;
            $query->where(function ($sub) use ($q) {
                $sub->where('u.name', 'like', "%{$q}%")
                    ->orWhere('o.name', 'like', "%{$q}%");
            });
        }

        $threshold = (float) (SettingsController::allSettings()['cash_variance_alert_threshold'] ?? 5);

        $shifts = $query->orderByDesc('sh.id')->limit(100)->get()->map(function ($shift) use ($threshold) {
            $variance = $shift->cash_variance !== null ? (float) $shift->cash_variance : null;
            $shift->variance_alert = $shift->status === 'closed' && $variance !== null && abs($variance) > $threshold;
            $shift->variance_threshold = $threshold;
            return $shift;
        });

        return response()->json([
            'status' => 'success',
            'data' => $shifts,
            'meta' => [
                'variance_threshold' => $threshold,
            ],
        ]);
    }

    public function zReport($id)
    {
        $shift = DB::table('shifts as sh')
            ->leftJoin('users as u', 'sh.user_id', '=', 'u.id')
            ->leftJoin('outlets as o', 'sh.outlet_id', '=', 'o.id')
            ->select('sh.*', 'u.name as cashier_name', 'o.name as outlet_name')
            ->where('sh.id', $id)
            ->first();

        if (!$shift) {
            return response()->json(['status' => 'error', 'message' => 'Shift not found.'], 404);
        }

        $salesStats = DB::table('sales')
            ->where('shift_id', $shift->id)
            ->selectRaw("
                COUNT(CASE WHEN status = 'completed' THEN 1 END) as sales_count,
                COALESCE(SUM(CASE WHEN status = 'completed' THEN subtotal ELSE 0 END), 0) as gross_sales,
                COALESCE(SUM(CASE WHEN status = 'completed' THEN discount_total ELSE 0 END), 0) as discount_total,
                COALESCE(SUM(CASE WHEN status = 'completed' THEN tax_total ELSE 0 END), 0) as tax_total,
                COALESCE(SUM(CASE WHEN status = 'completed' THEN grand_total ELSE 0 END), 0) as net_sales,
                COUNT(CASE WHEN status IN ('refunded', 'cancelled') THEN 1 END) as refunded_count,
                COALESCE(SUM(CASE WHEN status IN ('refunded', 'cancelled') THEN grand_total ELSE 0 END), 0) as refunded_total
            ")
            ->first();

        $tenders = DB::table('sales as s')
            ->join('payments as p', 's.id', '=', 'p.sale_id')
            ->where('s.shift_id', $shift->id)
            ->where('p.status', 'paid')
            ->select('p.tender_type', DB::raw('COUNT(*) as tx_count'), DB::raw('SUM(p.amount) as total'))
            ->groupBy('p.tender_type')
            ->get();

        $movements = DB::table('cash_drawer_movements as m')
            ->leftJoin('users as u', 'm.user_id', '=', 'u.id')
            ->where('m.shift_id', $shift->id)
            ->select('m.id', 'm.type', 'm.amount', 'm.reason', 'u.name as user_name', 'm.created_at')
            ->orderBy('m.id')
            ->get();

        $cashSales = DB::table('sales as s')
            ->join('payments as p', 's.id', '=', 'p.sale_id')
            ->where('s.shift_id', $shift->id)
            ->where('p.tender_type', 'cash')
            ->where('p.status', 'paid')
            ->sum('p.amount');

        $cashIn = $movements->where('type', 'in')->sum('amount');
        $cashOut = $movements->where('type', 'out')->sum('amount');
        $expectedCash = (float) $shift->opening_float + (float) $cashSales + (float) $cashIn - (float) $cashOut;

        return response()->json([
            'status' => 'success',
            'data' => [
                'shift' => $shift,
                'totals' => [
                    'sales_count' => (int) ($salesStats->sales_count ?? 0),
                    'gross_sales' => (float) ($salesStats->gross_sales ?? 0),
                    'discount_total' => (float) ($salesStats->discount_total ?? 0),
                    'tax_total' => (float) ($salesStats->tax_total ?? 0),
                    'net_sales' => (float) ($salesStats->net_sales ?? 0),
                    'refunded_count' => (int) ($salesStats->refunded_count ?? 0),
                    'refunded_total' => (float) ($salesStats->refunded_total ?? 0),
                ],
                'tenders' => $tenders,
                'cash_drawer' => [
                    'opening_float' => (float) $shift->opening_float,
                    'cash_sales' => (float) $cashSales,
                    'cash_in' => (float) $cashIn,
                    'cash_out' => (float) $cashOut,
                    'expected_cash' => $expectedCash,
                    'counted_cash' => $shift->counted_cash !== null ? (float) $shift->counted_cash : null,
                    'cash_variance' => $shift->cash_variance !== null ? (float) $shift->cash_variance : null,
                ],
                'movements' => $movements,
            ],
        ]);
    }

    public function active(Request $request)
    {
        $userId = $request->user()->id;

        $shift = DB::table('shifts')
            ->where('user_id', $userId)
            ->where('status', 'open')
            ->orderBy('id', 'desc')
            ->first();

        if (!$shift) {
            return response()->json([
                'status' => 'success',
                'data' => null,
            ]);
        }

        $cashSales = DB::table('sales as s')
            ->join('payments as p', 's.id', '=', 'p.sale_id')
            ->where('s.shift_id', $shift->id)
            ->where('p.tender_type', 'cash')
            ->where('p.status', 'paid')
            ->sum('p.amount');

        $cashIn = DB::table('cash_drawer_movements')
            ->where('shift_id', $shift->id)
            ->where('type', 'in')
            ->sum('amount');

        $cashOut = DB::table('cash_drawer_movements')
            ->where('shift_id', $shift->id)
            ->where('type', 'out')
            ->sum('amount');

        $expectedCash = $shift->opening_float + $cashSales + $cashIn - $cashOut;

        return response()->json([
            'status' => 'success',
            'data' => [
                'shift' => $shift,
                'summary' => [
                    'opening_float' => (float)$shift->opening_float,
                    'cash_sales' => (float)$cashSales,
                    'cash_in' => (float)$cashIn,
                    'cash_out' => (float)$cashOut,
                    'expected_cash' => (float)$expectedCash,
                ],
            ],
        ]);
    }

    public function open(Request $request)
    {
        $user = $request->user();

        // Check if user already has an active shift
        $existing = DB::table('shifts')
            ->where('user_id', $user->id)
            ->where('status', 'open')
            ->first();

        if ($existing) {
            return response()->json([
                'status' => 'error',
                'message' => 'You already have an active open shift.',
                'data' => $existing,
            ], 422);
        }

        $validated = $request->validate([
            'opening_float' => 'required|numeric|min:0',
            'outlet_id' => 'nullable|integer',
            'register_id' => 'nullable|integer',
        ]);

        $outletId = $validated['outlet_id'] ?? $user->outlet_id ?? 1;
        $registerId = $validated['register_id'] ?? 1;

        $shiftId = DB::table('shifts')->insertGetId([
            'outlet_id' => $outletId,
            'register_id' => $registerId,
            'user_id' => $user->id,
            'opened_at' => now(),
            'opening_float' => $validated['opening_float'],
            'expected_cash' => $validated['opening_float'],
            'status' => 'open',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $shift = DB::table('shifts')->where('id', $shiftId)->first();

        return response()->json([
            'status' => 'success',
            'message' => 'Shift opened successfully.',
            'data' => $shift,
        ], 201);
    }

    public function cashMovement(Request $request, $id)
    {
        $validated = $request->validate([
            'type' => 'required|in:in,out',
            'amount' => 'required|numeric|min:0.01',
            'reason' => 'required|string|max:255',
        ]);

        $shift = DB::table('shifts')->where('id', $id)->first();
        if (!$shift || $shift->status !== 'open') {
            return response()->json(['status' => 'error', 'message' => 'Active open shift not found.'], 404);
        }

        $movementId = DB::table('cash_drawer_movements')->insertGetId([
            'shift_id' => $shift->id,
            'user_id' => $request->user()->id,
            'type' => $validated['type'],
            'amount' => $validated['amount'],
            'reason' => $validated['reason'],
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Cash drawer movement recorded.',
            'data' => ['id' => $movementId],
        ]);
    }

    public function close(Request $request, $id)
    {
        $validated = $request->validate([
            'counted_cash' => 'required|numeric|min:0',
            'closing_note' => 'nullable|string',
        ]);

        $shift = DB::table('shifts')->where('id', $id)->first();
        if (!$shift || $shift->status !== 'open') {
            return response()->json(['status' => 'error', 'message' => 'Active open shift not found.'], 404);
        }

        $cashSales = DB::table('sales as s')
            ->join('payments as p', 's.id', '=', 'p.sale_id')
            ->where('s.shift_id', $shift->id)
            ->where('p.tender_type', 'cash')
            ->where('p.status', 'paid')
            ->sum('p.amount');

        $cashIn = DB::table('cash_drawer_movements')->where('shift_id', $shift->id)->where('type', 'in')->sum('amount');
        $cashOut = DB::table('cash_drawer_movements')->where('shift_id', $shift->id)->where('type', 'out')->sum('amount');

        $expectedCash = $shift->opening_float + $cashSales + $cashIn - $cashOut;
        $countedCash = (float)$validated['counted_cash'];
        $cashVariance = round($countedCash - $expectedCash, 2);

        $settings = SettingsController::allSettings();
        $threshold = (float) ($settings['cash_variance_alert_threshold'] ?? 5);
        $varianceAlert = abs($cashVariance) > $threshold;

        DB::table('shifts')->where('id', $shift->id)->update([
            'closed_at' => now(),
            'expected_cash' => $expectedCash,
            'counted_cash' => $countedCash,
            'cash_variance' => $cashVariance,
            'status' => 'closed',
            'closing_note' => $validated['closing_note'] ?? null,
            'updated_at' => now(),
        ]);

        if ($varianceAlert) {
            AuditLogger::log(
                $request,
                'shift.variance_alert',
                'shift',
                (int) $shift->id,
                "Cash variance $" . number_format($cashVariance, 2) . " exceeded threshold $" . number_format($threshold, 2)
            );
        }

        return response()->json([
            'status' => 'success',
            'message' => $varianceAlert
                ? "Shift closed with cash variance alert ($" . number_format($cashVariance, 2) . ")."
                : 'Shift closed successfully.',
            'data' => [
                'shift_id' => $shift->id,
                'expected_cash' => $expectedCash,
                'counted_cash' => $countedCash,
                'cash_variance' => $cashVariance,
                'variance_alert' => $varianceAlert,
                'variance_threshold' => $threshold,
            ],
        ]);
    }
}
