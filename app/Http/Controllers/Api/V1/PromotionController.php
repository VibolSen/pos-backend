<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PromotionController extends Controller
{
    public function index(Request $request)
    {
        $query = DB::table('promotions');

        if ($request->filled('q')) {
            $q = $request->q;
            $query->where(function ($sub) use ($q) {
                $sub->where('name', 'like', "%{$q}%")
                    ->orWhere('code', 'like', "%{$q}%");
            });
        }

        if ($request->filled('is_active')) {
            $query->where('is_active', (bool) $request->is_active);
        }

        $promotions = $query->orderByDesc('id')->get();

        return response()->json([
            'status' => 'success',
            'data' => $promotions,
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'code' => 'required|string|max:64|unique:promotions,code',
            'type' => 'required|in:percentage,fixed',
            'value' => 'required|numeric|min:0.01',
            'min_spend' => 'nullable|numeric|min:0',
            'is_active' => 'nullable|boolean',
            'starts_at' => 'nullable|date',
            'ends_at' => 'nullable|date',
        ]);

        $id = DB::table('promotions')->insertGetId([
            'name' => $validated['name'],
            'code' => strtoupper(trim($validated['code'])),
            'type' => $validated['type'],
            'value' => $validated['value'],
            'min_spend' => $validated['min_spend'] ?? 0,
            'is_active' => $validated['is_active'] ?? true,
            'starts_at' => $validated['starts_at'] ?? null,
            'ends_at' => $validated['ends_at'] ?? null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Promotion created.',
            'data' => DB::table('promotions')->where('id', $id)->first(),
        ], 201);
    }

    public function update(Request $request, $id)
    {
        $promo = DB::table('promotions')->where('id', $id)->first();
        if (!$promo) {
            return response()->json(['status' => 'error', 'message' => 'Promotion not found.'], 404);
        }

        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'code' => "sometimes|required|string|max:64|unique:promotions,code,{$id}",
            'type' => 'sometimes|required|in:percentage,fixed',
            'value' => 'sometimes|required|numeric|min:0.01',
            'min_spend' => 'nullable|numeric|min:0',
            'is_active' => 'nullable|boolean',
            'starts_at' => 'nullable|date',
            'ends_at' => 'nullable|date',
        ]);

        if (isset($validated['code'])) {
            $validated['code'] = strtoupper(trim($validated['code']));
        }

        DB::table('promotions')->where('id', $id)->update(array_merge($validated, ['updated_at' => now()]));

        return response()->json([
            'status' => 'success',
            'message' => 'Promotion updated.',
            'data' => DB::table('promotions')->where('id', $id)->first(),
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
        ]);

        $code = strtoupper(trim($validated['code']));
        $subtotal = (float) $validated['subtotal'];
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

        $discount = $promo->type === 'percentage'
            ? round($subtotal * ((float) $promo->value / 100), 2)
            : min($subtotal, (float) $promo->value);

        return response()->json([
            'status' => 'success',
            'data' => [
                'promotion' => $promo,
                'discount_amount' => $discount,
            ],
        ]);
    }
}
