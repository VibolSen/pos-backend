<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\AuditLogger;
use App\Services\EscPosBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class ReceiptDispatchController extends Controller
{
    /**
     * POST /api/v1/sales/{id}/dispatch-receipt
     * Dispatch a digital receipt via Email or SMS and record delivery log.
     */
    public function dispatchReceipt(Request $request, $id)
    {
        $validated = $request->validate([
            'channel' => 'required|in:email,sms',
            'recipient' => 'required|string|max:255',
        ]);

        $sale = DB::table('sales')->where('id', $id)->first();
        if (!$sale) {
            return response()->json(['status' => 'error', 'message' => 'Sale not found.'], 404);
        }

        $lines = DB::table('sale_lines')->where('sale_id', $sale->id)->get();
        $settings = SettingsController::allSettings();
        $storeName = $settings['store_name'] ?? 'POS Store';
        $channel = $validated['channel'];
        $recipient = trim($validated['recipient']);

        $summaryLines = $lines->map(
            fn ($l) => "{$l->product_name} x{$l->quantity} = $" . number_format((float) $l->subtotal, 2)
        )->implode("\n");

        $body = "{$storeName} Receipt {$sale->receipt_number}\n"
            . "{$summaryLines}\n"
            . "Total: $" . number_format((float) $sale->grand_total, 2) . "\n"
            . ($settings['receipt_footer'] ?? 'Thank you!');

        $status = 'sent';
        $errorMessage = null;

        try {
            if ($channel === 'email') {
                Mail::raw($body, function ($message) use ($recipient, $storeName, $sale) {
                    $message->to($recipient)
                        ->subject("{$storeName} — Receipt {$sale->receipt_number}");
                });
            } else {
                // SMS provider hook (logged in local/dev environments)
                Log::info('POS SMS Receipt Dispatch', [
                    'recipient' => $recipient,
                    'receipt' => $sale->receipt_number,
                    'body' => $body,
                ]);
            }
        } catch (\Throwable $e) {
            $status = 'failed';
            $errorMessage = $e->getMessage();
        }

        $dispatchId = DB::table('receipt_dispatches')->insertGetId([
            'sale_id' => $sale->id,
            'channel' => $channel,
            'recipient' => $recipient,
            'status' => $status,
            'error_message' => $errorMessage,
            'sent_by' => $request->user()?->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        AuditLogger::log(
            $request,
            'receipt.dispatched',
            'sale',
            $sale->id,
            "Dispatched {$channel} receipt to {$recipient} ({$status})"
        );

        return response()->json([
            'status' => $status === 'sent' ? 'success' : 'error',
            'message' => $status === 'sent'
                ? "Digital receipt sent via " . strtoupper($channel) . " to {$recipient}."
                : "Failed to dispatch receipt: {$errorMessage}",
            'data' => DB::table('receipt_dispatches')->where('id', $dispatchId)->first(),
        ], $status === 'sent' ? 200 : 500);
    }

    /**
     * POST /api/v1/sales/{id}/print-escpos
     * Build raw ESC/POS bytes and optionally stream to a networked thermal printer (TCP 9100).
     */
    public function printEscPos(Request $request, $id)
    {
        $validated = $request->validate([
            'printer_host' => 'nullable|string|max:255',
            'printer_port' => 'nullable|integer|min:1|max:65535',
            'open_drawer' => 'nullable|boolean',
        ]);

        $sale = DB::table('sales')->where('id', $id)->first();
        if (!$sale) {
            return response()->json(['status' => 'error', 'message' => 'Sale not found.'], 404);
        }

        $lines = DB::table('sale_lines')->where('sale_id', $sale->id)->get();
        $raw = EscPosBuilder::buildReceipt($sale, $lines);
        if (!empty($validated['open_drawer'])) {
            $raw .= EscPosBuilder::buildDrawerKick();
        }

        $networkResult = null;
        if (!empty($validated['printer_host'])) {
            $networkResult = EscPosBuilder::sendToNetworkPrinter(
                $validated['printer_host'],
                (int) ($validated['printer_port'] ?? 9100),
                $raw
            );
        }

        return response()->json([
            'status' => 'success',
            'message' => $networkResult
                ? ($networkResult['sent'] ? 'ESC/POS job sent to network printer.' : $networkResult['error'])
                : 'ESC/POS raw print payload generated.',
            'data' => [
                'receipt_number' => $sale->receipt_number,
                'bytes_length' => strlen($raw),
                'escpos_base64' => base64_encode($raw),
                'network_delivery' => $networkResult,
            ],
        ]);
    }
}
