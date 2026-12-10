<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\CheckoutService;
use Illuminate\Http\Request;
use Exception;

class CheckoutController extends Controller
{
    protected CheckoutService $checkoutService;

    public function __construct(CheckoutService $checkoutService)
    {
        $this->checkoutService = $checkoutService;
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'outlet_id' => 'required|integer',
            'register_id' => 'required|integer',
            'shift_id' => 'nullable|integer',
            'idempotency_key' => 'required|string',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|integer',
            'items.*.variant_id' => 'nullable|integer',
            'items.*.unit_id' => 'nullable|integer',
            'items.*.quantity' => 'required|numeric|min:0.01',
            'tender_type' => 'required|string',
            'payments' => 'nullable|array|min:1',
            'payments.*.tender_type' => 'required_with:payments|string|in:cash,khqr,aba_payway,card,gift_card',
            'payments.*.amount' => 'required_with:payments|numeric|min:0.01',
            'currency' => 'nullable|string|in:USD,KHR',
            'tax_total' => 'nullable|numeric|min:0',
            'discount_total' => 'nullable|numeric|min:0',
            'discount_reason' => 'nullable|string|max:255',
            'service_charge' => 'nullable|numeric|min:0',
            'order_type' => 'nullable|in:dine_in,takeaway,delivery',
            'table_id' => 'nullable|integer',
            'training_mode' => 'nullable|boolean',
            'customer_id' => 'nullable|integer|exists:customers,id',
            'redeem_points' => 'nullable|integer|min:0',
            'gift_card_code' => 'nullable|string|max:64',
            'emv_reference' => 'nullable|string|max:64',
        ]);

        try {
            $user = $request->user();
            if ($user->role !== 'super_admin' && $user->outlet_id) {
                $validated['outlet_id'] = (int) $user->outlet_id;
            }
            $result = $this->checkoutService->finalizeSale($validated, $user);

            return response()->json([
                'status' => 'success',
                'message' => $result['is_duplicate'] ? 'Sale already processed' : 'Sale completed successfully',
                'data' => $result,
            ], $result['is_duplicate'] ? 200 : 201);
        } catch (Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 400);
        }
    }
}
