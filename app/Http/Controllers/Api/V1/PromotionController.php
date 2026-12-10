<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class PromotionController extends Controller
{
    private function decodePromotion(object $promo): object
    {
        $targetIds = json_decode((string) ($promo->target_ids ?? '[]'), true);
        $promo->target_ids = is_array($targetIds) ? array_map('intval', $targetIds) : [];
        $promo->is_active = (bool) $promo->is_active;
        $promo->auto_apply = (bool) ($promo->auto_apply ?? false);
        $promo->scope = $promo->scope ?? 'cart';

        return $promo;
    }

    private function buildCartLines(array $items): array
    {
        if (empty($items)) {
            return ['lines' => [], 'subtotal' => 0.0];
        }

        $productIds = array_values(array_unique(array_map(fn ($i) => (int) $i['product_id'], $items)));
        $products = DB::table('products')
            ->whereIn('id', $productIds)
            ->get(['id', 'name', 'category_id', 'selling_price as price'])
            ->keyBy('id');

        $unitIds = array_values(array_unique(array_filter(array_map(fn ($i) => isset($i['unit_id']) ? (int) $i['unit_id'] : 0, $items))));
        $units = (!empty($unitIds) && DB::getSchemaBuilder()->hasTable('product_units'))
            ? DB::table('product_units')->whereIn('id', $unitIds)->get()->keyBy('id')
            : collect();

        $lines = [];
        $subtotal = 0.0;
        foreach ($items as $item) {
            $pid = (int) $item['product_id'];
            $qty = max(0, (int) ($item['quantity'] ?? 0));
            $product = $products->get($pid);
            if (!$product || $qty <= 0) {
                continue;
            }
            $unit = !empty($item['unit_id']) ? $units->get((int) $item['unit_id']) : null;
            $price = ($unit && (int) $unit->product_id === $pid)
                ? (float) $unit->selling_price
                : (float) $product->price;
            $lineTotal = round($price * $qty, 2);
            $subtotal += $lineTotal;
            $lines[] = [
                'product_id' => $pid,
                'name' => $product->name,
                'category_id' => $product->category_id ? (int) $product->category_id : null,
                'price' => $price,
                'quantity' => $qty,
                'line_total' => $lineTotal,
            ];
        }

        return ['lines' => $lines, 'subtotal' => round($subtotal, 2)];
    }

    private function calculateEffect(object $promo, array $lines, float $subtotal): array
    {
        $scope = $promo->scope ?? 'cart';
        $targetIds = $promo->target_ids ?? [];

        $matchingLines = array_values(array_filter($lines, function ($line) use ($scope, $targetIds) {
            if ($scope === 'product') {
                return in_array($line['product_id'], $targetIds, true);
            }
            if ($scope === 'category') {
                return $line['category_id'] !== null && in_array($line['category_id'], $targetIds, true);
            }

            return true;
        }));

        if ($scope !== 'cart' && empty($matchingLines)) {
            return ['discount' => 0.0, 'free_item' => null];
        }

        $eligibleSubtotal = empty($lines)
            ? $subtotal
            : array_reduce($matchingLines, fn ($sum, $l) => $sum + $l['line_total'], 0.0);

        if ($promo->type === 'percentage') {
            return [
                'discount' => round($eligibleSubtotal * ((float) $promo->value / 100), 2),
                'free_item' => null,
            ];
        }

        if ($promo->type === 'fixed') {
            return [
                'discount' => round(min($eligibleSubtotal, (float) $promo->value), 2),
                'free_item' => null,
            ];
        }

        // BOGO / Buy X Get Y
        $buyQty = max(1, (int) ($promo->buy_qty ?? 1));
        $getQty = max(1, (int) ($promo->get_qty ?? 1));
        $discountPct = min(100.0, max(1.0, (float) ($promo->value ?? 100)));
        $matchedUnits = array_reduce($matchingLines, fn ($sum, $l) => $sum + $l['quantity'], 0);

        if ($matchedUnits < $buyQty) {
            return ['discount' => 0.0, 'free_item' => null];
        }

        $rewardProductId = $promo->reward_product_id ? (int) $promo->reward_product_id : null;
        if ($rewardProductId !== null) {
            $rewardProduct = DB::table('products')
                ->where('id', $rewardProductId)
                ->first(['id', 'name', 'selling_price as price']);
            if (!$rewardProduct) {
                return ['discount' => 0.0, 'free_item' => null];
            }

            $eligibleFreeUnits = intdiv($matchedUnits, $buyQty) * $getQty;
            $inCartRewardQty = 0;
            foreach ($lines as $line) {
                if ($line['product_id'] === $rewardProductId) {
                    $inCartRewardQty += $line['quantity'];
                }
            }

            $discountedUnits = min($inCartRewardQty, $eligibleFreeUnits);
            $discount = round($discountedUnits * (float) $rewardProduct->price * ($discountPct / 100), 2);

            return [
                'discount' => $discount,
                'free_item' => [
                    'promotion_id' => $promo->id,
                    'promotion_name' => $promo->name,
                    'product_id' => $rewardProduct->id,
                    'product_name' => $rewardProduct->name,
                    'quantity' => $eligibleFreeUnits,
                    'in_cart' => $inCartRewardQty,
                ],
            ];
        }

        // Same-item BOGO (e.g., Buy 1 Get 1 Free)
        $groupSize = $buyQty + $getQty;
        if ($matchedUnits < $groupSize) {
            return ['discount' => 0.0, 'free_item' => null];
        }

        $freeUnits = intdiv($matchedUnits, $groupSize) * $getQty;
        $unitPrices = [];
        foreach ($matchingLines as $line) {
            for ($i = 0; $i < $line['quantity']; $i++) {
                $unitPrices[] = $line['price'];
            }
        }
        sort($unitPrices);
        $discount = 0.0;
        for ($i = 0; $i < min($freeUnits, count($unitPrices)); $i++) {
            $discount += $unitPrices[$i] * ($discountPct / 100);
        }

        return [
            'discount' => round($discount, 2),
            'free_item' => null,
        ];
    }

    public function index(Request $request)
    {
        $query = DB::table('promotions');

        if ($request->filled('q')) {
            $q = $request->q;
            $query->where(function ($sub) use ($q) {
                $sub->where('name', 'like', "%{$q}%")
                    ->orWhere('code', 'like', "%{$q}%")
                    ->orWhere('event_name', 'like', "%{$q}%");
            });
        }

        if ($request->filled('is_active')) {
            $query->where('is_active', (bool) $request->is_active);
        }

        $promotions = $query->orderByDesc('id')->get()->map(fn ($p) => $this->decodePromotion($p));

        return response()->json([
            'status' => 'success',
            'data' => $promotions,
        ]);
    }

    public function store(Request $request)
    {
        $autoApply = (bool) $request->input('auto_apply', false);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'code' => [
                $autoApply ? 'nullable' : 'required',
                'string',
                'max:64',
                'unique:promotions,code',
            ],
            'type' => 'required|in:percentage,fixed,bogo',
            'scope' => 'nullable|in:cart,product,category',
            'target_ids' => 'nullable|array',
            'target_ids.*' => 'integer',
            'buy_qty' => 'nullable|integer|min:1',
            'get_qty' => 'nullable|integer|min:1',
            'reward_product_id' => 'nullable|integer|exists:products,id',
            'value' => 'required|numeric|min:0.01',
            'min_spend' => 'nullable|numeric|min:0',
            'is_active' => 'nullable|boolean',
            'auto_apply' => 'nullable|boolean',
            'event_name' => 'nullable|string|max:120',
            'starts_at' => 'nullable|date',
            'ends_at' => 'nullable|date',
        ]);

        $code = !empty($validated['code']) ? strtoupper(trim($validated['code'])) : null;

        $id = DB::table('promotions')->insertGetId([
            'name' => $validated['name'],
            'code' => $code,
            'type' => $validated['type'],
            'scope' => $validated['scope'] ?? 'cart',
            'target_ids' => !empty($validated['target_ids']) ? json_encode(array_values($validated['target_ids'])) : null,
            'buy_qty' => $validated['type'] === 'bogo' ? ($validated['buy_qty'] ?? 1) : null,
            'get_qty' => $validated['type'] === 'bogo' ? ($validated['get_qty'] ?? 1) : null,
            'reward_product_id' => $validated['type'] === 'bogo' ? ($validated['reward_product_id'] ?? null) : null,
            'value' => $validated['value'],
            'min_spend' => $validated['min_spend'] ?? 0,
            'is_active' => $validated['is_active'] ?? true,
            'auto_apply' => $autoApply,
            'event_name' => $validated['event_name'] ?? null,
            'starts_at' => $validated['starts_at'] ?? null,
            'ends_at' => $validated['ends_at'] ?? null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $created = $this->decodePromotion(DB::table('promotions')->where('id', $id)->first());

        return response()->json([
            'status' => 'success',
            'message' => 'Promotion created.',
            'data' => $created,
        ], 201);
    }

    public function update(Request $request, $id)
    {
        $promo = DB::table('promotions')->where('id', $id)->first();
        if (!$promo) {
            return response()->json(['status' => 'error', 'message' => 'Promotion not found.'], 404);
        }

        $autoApply = $request->has('auto_apply')
            ? (bool) $request->input('auto_apply')
            : (bool) ($promo->auto_apply ?? false);

        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'code' => [
                $autoApply ? 'nullable' : 'sometimes|required',
                'string',
                'max:64',
                Rule::unique('promotions', 'code')->ignore($id),
            ],
            'type' => 'sometimes|required|in:percentage,fixed,bogo',
            'scope' => 'nullable|in:cart,product,category',
            'target_ids' => 'nullable|array',
            'target_ids.*' => 'integer',
            'buy_qty' => 'nullable|integer|min:1',
            'get_qty' => 'nullable|integer|min:1',
            'reward_product_id' => 'nullable|integer|exists:products,id',
            'value' => 'sometimes|required|numeric|min:0.01',
            'min_spend' => 'nullable|numeric|min:0',
            'is_active' => 'nullable|boolean',
            'auto_apply' => 'nullable|boolean',
            'event_name' => 'nullable|string|max:120',
            'starts_at' => 'nullable|date',
            'ends_at' => 'nullable|date',
        ]);

        $update = ['updated_at' => now()];
        foreach (['name', 'type', 'scope', 'buy_qty', 'get_qty', 'reward_product_id', 'value', 'min_spend', 'is_active', 'auto_apply', 'event_name', 'starts_at', 'ends_at'] as $field) {
            if (array_key_exists($field, $validated)) {
                $update[$field] = $validated[$field];
            }
        }
        if (array_key_exists('code', $validated)) {
            $update['code'] = !empty($validated['code']) ? strtoupper(trim($validated['code'])) : null;
        }
        if (array_key_exists('target_ids', $validated)) {
            $update['target_ids'] = !empty($validated['target_ids'])
                ? json_encode(array_values($validated['target_ids']))
                : null;
        }

        DB::table('promotions')->where('id', $id)->update($update);
        $updated = $this->decodePromotion(DB::table('promotions')->where('id', $id)->first());

        return response()->json([
            'status' => 'success',
            'message' => 'Promotion updated.',
            'data' => $updated,
        ]);
    }

    public function destroy($id)
    {
        DB::table('promotions')->where('id', $id)->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Promotion deleted.',
        ]);
    }

    public function validateCode(Request $request)
    {
        $validated = $request->validate([
            'code' => 'required|string|max:64',
            'subtotal' => 'required|numeric|min:0',
            'items' => 'nullable|array',
            'items.*.product_id' => 'required_with:items|integer',
            'items.*.unit_id' => 'nullable|integer',
            'items.*.quantity' => 'required_with:items|integer|min:1',
        ]);

        $code = strtoupper(trim($validated['code']));
        $cart = $this->buildCartLines($validated['items'] ?? []);
        $subtotal = !empty($cart['lines']) ? $cart['subtotal'] : (float) $validated['subtotal'];
        $today = now()->toDateString();

        $promo = DB::table('promotions')
            ->where('code', $code)
            ->where('is_active', true)
            ->first();

        if (!$promo) {
            return response()->json(['status' => 'error', 'message' => 'Invalid or inactive promo code.'], 404);
        }

        if ($promo->starts_at && $today < $promo->starts_at) {
            return response()->json(['status' => 'error', 'message' => 'Promotion has not started yet.'], 422);
        }

        if ($promo->ends_at && $today > $promo->ends_at) {
            return response()->json(['status' => 'error', 'message' => 'Promotion has expired.'], 422);
        }

        if ($subtotal < (float) $promo->min_spend) {
            return response()->json([
                'status' => 'error',
                'message' => 'Minimum spend of $' . number_format((float) $promo->min_spend, 2) . ' required.',
            ], 422);
        }

        $promo = $this->decodePromotion($promo);
        $effect = $this->calculateEffect($promo, $cart['lines'], $subtotal);

        return response()->json([
            'status' => 'success',
            'data' => [
                'promotion' => $promo,
                'discount_amount' => $effect['discount'],
                'free_item' => $effect['free_item'],
            ],
        ]);
    }

    public function evaluate(Request $request)
    {
        $validated = $request->validate([
            'items' => 'nullable|array',
            'items.*.product_id' => 'required_with:items|integer',
            'items.*.unit_id' => 'nullable|integer',
            'items.*.quantity' => 'required_with:items|integer|min:1',
            'subtotal' => 'nullable|numeric|min:0',
            'code' => 'nullable|string|max:64',
        ]);

        $cart = $this->buildCartLines($validated['items'] ?? []);
        $subtotal = !empty($cart['lines']) ? $cart['subtotal'] : (float) ($validated['subtotal'] ?? 0);
        $today = now()->toDateString();

        $activePromos = DB::table('promotions')
            ->where('is_active', true)
            ->where('auto_apply', true)
            ->get()
            ->map(fn ($p) => $this->decodePromotion($p));

        $applied = [];
        $freeItems = [];
        $totalDiscount = 0.0;

        $evaluateOne = function (object $promo) use ($cart, $subtotal, $today, &$applied, &$freeItems, &$totalDiscount) {
            if ($promo->starts_at && $today < $promo->starts_at) {
                return;
            }
            if ($promo->ends_at && $today > $promo->ends_at) {
                return;
            }
            if ($subtotal < (float) $promo->min_spend) {
                return;
            }

            $effect = $this->calculateEffect($promo, $cart['lines'], $subtotal);
            if ($effect['discount'] > 0 || $effect['free_item'] !== null) {
                $totalDiscount += $effect['discount'];
                $applied[] = [
                    'id' => $promo->id,
                    'name' => $promo->name,
                    'code' => $promo->code,
                    'event_name' => $promo->event_name,
                    'type' => $promo->type,
                    'scope' => $promo->scope,
                    'auto_apply' => $promo->auto_apply,
                    'discount_amount' => $effect['discount'],
                ];
                if ($effect['free_item'] !== null) {
                    $freeItems[] = $effect['free_item'];
                }
            }
        };

        foreach ($activePromos as $promo) {
            $evaluateOne($promo);
        }

        if (!empty($validated['code'])) {
            $code = strtoupper(trim($validated['code']));
            $codePromo = DB::table('promotions')
                ->where('code', $code)
                ->where('is_active', true)
                ->first();
            if ($codePromo && !$codePromo->auto_apply) {
                $evaluateOne($this->decodePromotion($codePromo));
            }
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'discount_amount' => round(min($subtotal, $totalDiscount), 2),
                'applied_promotions' => $applied,
                'free_items' => $freeItems,
            ],
        ]);
    }
}
