<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class EmvPaymentController extends Controller
{
    /**
     * Authorize a P2PE tokenized EMV card terminal payment.
     */
    public function authorizePayment(Request $request)
    {
        $validated = $request->validate([
            'outlet_id' => 'nullable|integer|exists:outlets,id',
            'amount' => 'required|numeric|min:0.01',
            'currency' => 'nullable|in:USD,KHR',
            'entry_mode' => 'nullable|in:chip,contactless,swipe',
            'card_brand' => 'nullable|string|max:32',
            'card_last4' => 'nullable|string|size:4',
            'simulate_decline' => 'nullable|boolean',
        ]);

        $outletId = (int) ($validated['outlet_id'] ?? $request->user()?->outlet_id ?? 1);
        $reference = 'EMV-' . date('YmdHis') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
        $declined = (bool) ($validated['simulate_decline'] ?? false);
        $brand = $validated['card_brand'] ?? 'VISA';
        $last4 = $validated['card_last4'] ?? '4242';
        $p2peToken = 'p2pe_' . hash('sha256', $reference . '|' . $last4 . '|' . microtime(true));
        $authCode = $declined ? null : strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
        $status = $declined ? 'declined' : 'approved';
        $declineReason = $declined ? 'Insufficient funds / issuer declined (code 51)' : null;

        $id = DB::table('emv_transactions')->insertGetId([
            'reference' => $reference,
            'outlet_id' => $outletId,
            'user_id' => $request->user()?->id,
            'amount' => $validated['amount'],
            'currency' => $validated['currency'] ?? 'USD',
            'entry_mode' => $validated['entry_mode'] ?? 'chip',
            'card_brand' => $brand,
            'card_last4' => $last4,
            'auth_code' => $authCode,
            'p2pe_token' => $p2peToken,
            'status' => $status,
            'decline_reason' => $declineReason,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        AuditLogger::log(
            $request,
            $declined ? 'payment.emv_declined' : 'payment.emv_approved',
            'emv_transaction',
            $id,
            "EMV {$status} {$reference} ({$brand} ****{$last4})"
        );

        $record = DB::table('emv_transactions')->where('id', $id)->first();

        return response()->json([
            'status' => $declined ? 'error' : 'success',
            'message' => $declined ? $declineReason : 'EMV card payment approved.',
            'data' => $record,
        ], $declined ? 402 : 200);
    }

    public function status($reference)
    {
        $record = DB::table('emv_transactions')->where('reference', $reference)->first();
        if (!$record) {
            return response()->json(['status' => 'error', 'message' => 'EMV transaction not found.'], 404);
        }

        return response()->json([
            'status' => 'success',
            'data' => $record,
        ]);
    }
}
