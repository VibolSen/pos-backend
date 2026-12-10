<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\CheckoutService;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class OfflineSyncController extends Controller
{
    /**
     * GET /api/v1/inventory/sync
     * Delta synchronization snapshot for offline-first POS terminals.
     */
    public function syncInventory(Request $request)
    {
        $user = $request->user();
        $outletId = (int) $request->query('outlet_id', $user?->outlet_id ?? 1);
        $since = $request->query('since');

        $productsQuery = DB::table('products as p')
            ->leftJoin('inventory_balances as ib', function ($join) use ($outletId) {
                $join->on('p.id', '=', 'ib.product_id')
                     ->where('ib.outlet_id', '=', $outletId);
            })
            ->leftJoin('categories as c', 'p.category_id', '=', 'c.id')
            ->where('p.is_active', true)
            ->select(
                'p.id',
                'p.name',
                'p.sku',
                'p.barcode',
                'p.description',
                'p.selling_price as price',
                'p.selling_price',
                'p.cost_price',
                'p.image_url',
                'p.category_id',
                'c.name as category',
                'c.name as category_name',
                DB::raw('COALESCE(ib.on_hand, 0) as stock_on_hand'),
                'p.updated_at'
            );

        if (!empty($since)) {
            $productsQuery->where(function ($q) use ($since) {
                $q->where('p.updated_at', '>=', $since)
                  ->orWhere('ib.updated_at', '>=', $since);
            });
        }

        $products = $productsQuery->orderBy('p.name')->get();
        if ($products->isNotEmpty() && DB::getSchemaBuilder()->hasTable('product_units')) {
            $productIds = $products->pluck('id')->all();
            $unitsByProduct = DB::table('product_units')
                ->whereIn('product_id', $productIds)
                ->where('is_active', true)
                ->orderBy('conversion_factor')
                ->get()
                ->groupBy('product_id');

            $products = $products->map(function ($p) use ($unitsByProduct) {
                $p->units = $unitsByProduct->get($p->id, collect())->values()->all();
                return $p;
            });
        }
        $categories = DB::table('categories')->orderBy('name')->get();
        $settings = SettingsController::allSettings();

        return response()->json([
            'status' => 'success',
            'data' => [
                'server_time' => now()->toIso8601String(),
                'outlet_id' => $outletId,
                'delta' => !empty($since),
                'products' => $products,
                'categories' => $categories,
                'settings' => $settings,
            ],
        ]);
    }

    /**
     * POST /api/v1/sales/sync
     * Reconcile a batch of offline-queued sales with idempotency & conflict reporting.
     */
    public function syncSales(Request $request, CheckoutService $checkoutService)
    {
        $validated = $request->validate([
            'sales' => 'required|array|min:1|max:100',
            'sales.*.outlet_id' => 'required|integer|exists:outlets,id',
            'sales.*.register_id' => 'required|integer',
            'sales.*.shift_id' => 'nullable|integer',
            'sales.*.idempotency_key' => 'required|string|max:100',
            'sales.*.items' => 'required|array|min:1',
            'sales.*.items.*.product_id' => 'required|integer',
            'sales.*.items.*.variant_id' => 'nullable|integer',
            'sales.*.items.*.unit_id' => 'nullable|integer',
            'sales.*.items.*.quantity' => 'required|integer|min:1',
            'sales.*.tender_type' => 'required|string',
            'sales.*.payments' => 'nullable|array',
            'sales.*.currency' => 'nullable|in:USD,KHR',
            'sales.*.tax_total' => 'nullable|numeric|min:0',
            'sales.*.discount_total' => 'nullable|numeric|min:0',
            'sales.*.customer_id' => 'nullable|integer',
            'sales.*.redeem_points' => 'nullable|integer|min:0',
            'sales.*.gift_card_code' => 'nullable|string',
        ]);

        $user = $request->user();
        $synced = [];
        $duplicates = [];
        $conflicts = [];

        foreach ($validated['sales'] as $payload) {
            try {
                $result = $checkoutService->finalizeSale($payload, $user);
                if (!empty($result['is_duplicate'])) {
                    $duplicates[] = [
                        'idempotency_key' => $payload['idempotency_key'],
                        'receipt_number' => $result['sale']->receipt_number,
                    ];
                } else {
                    $synced[] = [
                        'idempotency_key' => $payload['idempotency_key'],
                        'sale_id' => $result['sale']->id,
                        'receipt_number' => $result['sale']->receipt_number,
                    ];
                }
            } catch (Exception $e) {
                $conflicts[] = [
                    'idempotency_key' => $payload['idempotency_key'],
                    'reason' => $e->getMessage(),
                ];
            }
        }

        return response()->json([
            'status' => 'success',
            'message' => sprintf(
                'Synced %d sale(s), %d duplicate(s), %d conflict(s).',
                count($synced),
                count($duplicates),
                count($conflicts)
            ),
            'data' => [
                'synced' => $synced,
                'duplicates' => $duplicates,
                'conflicts' => $conflicts,
            ],
        ]);
    }
}
