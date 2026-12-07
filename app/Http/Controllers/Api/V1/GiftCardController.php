<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class GiftCardController extends Controller
{
    public function index(Request $request)
    {
        $query = DB::table('gift_cards as gc')
            ->leftJoin('customers as c', 'gc.customer_id', '=', 'c.id')
            ->select('gc.*', 'c.name as customer_name');

        if ($request->filled('status')) {
            $query->where('gc.status', $request->status);
        }
        if ($request->filled('q')) {
            $q = $request->q;
            $query->where(function ($sub) use ($q) {
                $sub->where('gc.code', 'like', "%{$q}%")
                    ->orWhere('c.name', 'like', "%{$q}%");
            });
        }

        return response()->json([
            'status' => 'success',
            'data' => $query->orderByDesc('gc.id')->limit(200)->get(),
        ]);
    }

    public function lookup($code)
    {
        $card = DB::table('gift_cards as gc')
            ->leftJoin('customers as c', 'gc.customer_id', '=', 'c.id')
            ->select('gc.*', 'c.name as customer_name')
            ->where('gc.code', strtoupper(trim($code)))
            ->first();

        if (!$card) {
            return response()->json(['status' => 'error', 'message' => 'Gift card not found.'], 404);
        }

        $transactions = DB::table('gift_card_transactions')
            ->where('gift_card_id', $card->id)
            ->orderByDesc('id')
            ->limit(25)
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => [
                'card' => $card,
                'transactions' => $transactions,
            ],
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'code' => 'nullable|string|max:64|unique:gift_cards,code',
            'customer_id' => 'nullable|integer|exists:customers,id',
            'initial_balance' => 'required|numeric|min:1',
            'currency' => 'nullable|in:USD,KHR',
            'expires_at' => 'nullable|date',
        ]);

        $code = !empty($validated['code'])
            ? strtoupper(trim($validated['code']))
            : 'GC-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 8));
        $now = now();
        $userId = $request->user()?->id;

        $card = DB::transaction(function () use ($validated, $code, $now, $userId, $request) {
            $id = DB::table('gift_cards')->insertGetId([
                'code' => $code,
                'customer_id' => $validated['customer_id'] ?? null,
                'initial_balance' => $validated['initial_balance'],
                'current_balance' => $validated['initial_balance'],
                'currency' => $validated['currency'] ?? 'USD',
                'status' => 'active',
                'expires_at' => $validated['expires_at'] ?? null,
                'issued_by' => $userId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            DB::table('gift_card_transactions')->insert([
                'gift_card_id' => $id,
                'type' => 'issue',
                'amount' => $validated['initial_balance'],
                'balance_after' => $validated['initial_balance'],
                'user_id' => $userId,
                'notes' => 'Initial gift card issuance',
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            AuditLogger::log($request, 'gift_card.issued', 'gift_card', $id, "Issued gift card {$code}");

            return DB::table('gift_cards')->where('id', $id)->first();
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Gift card issued.',
            'data' => $card,
        ], 201);
    }

    public function topup(Request $request, $id)
    {
        $validated = $request->validate([
            'amount' => 'required|numeric|min:0.01',
            'notes' => 'nullable|string|max:255',
        ]);

        $card = DB::table('gift_cards')->where('id', $id)->first();
        if (!$card) {
            return response()->json(['status' => 'error', 'message' => 'Gift card not found.'], 404);
        }

        $updated = DB::transaction(function () use ($card, $validated, $request) {
            $newBalance = round((float) $card->current_balance + (float) $validated['amount'], 2);
            DB::table('gift_cards')->where('id', $card->id)->update([
                'current_balance' => $newBalance,
                'status' => 'active',
                'updated_at' => now(),
            ]);

            DB::table('gift_card_transactions')->insert([
                'gift_card_id' => $card->id,
                'type' => 'topup',
                'amount' => (float) $validated['amount'],
                'balance_after' => $newBalance,
                'user_id' => $request->user()?->id,
                'notes' => $validated['notes'] ?? 'Gift card top-up',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return DB::table('gift_cards')->where('id', $card->id)->first();
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Gift card topped up.',
            'data' => $updated,
        ]);
    }

    public function redeem(Request $request, $id)
    {
        $validated = $request->validate([
            'amount' => 'required|numeric|min:0.01',
            'sale_id' => 'nullable|integer',
            'notes' => 'nullable|string|max:255',
        ]);

        $card = DB::table('gift_cards')->where('id', $id)->first();
        if (!$card || $card->status !== 'active') {
            return response()->json(['status' => 'error', 'message' => 'Gift card is not active.'], 400);
        }
        if ($card->expires_at && $card->expires_at < now()->toDateString()) {
            return response()->json(['status' => 'error', 'message' => 'Gift card has expired.'], 400);
        }
        if ((float) $card->current_balance < (float) $validated['amount']) {
            return response()->json(['status' => 'error', 'message' => 'Insufficient gift card balance.'], 400);
        }

        $updated = DB::transaction(function () use ($card, $validated, $request) {
            $newBalance = round((float) $card->current_balance - (float) $validated['amount'], 2);
            DB::table('gift_cards')->where('id', $card->id)->update([
                'current_balance' => $newBalance,
                'status' => $newBalance <= 0 ? 'depleted' : 'active',
                'updated_at' => now(),
            ]);

            DB::table('gift_card_transactions')->insert([
                'gift_card_id' => $card->id,
                'sale_id' => $validated['sale_id'] ?? null,
                'type' => 'redeem',
                'amount' => -(float) $validated['amount'],
                'balance_after' => $newBalance,
                'user_id' => $request->user()?->id,
                'notes' => $validated['notes'] ?? 'Gift card redemption',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return DB::table('gift_cards')->where('id', $card->id)->first();
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Gift card redeemed.',
            'data' => $updated,
        ]);
    }

    public function update(Request $request, $id)
    {
        $card = DB::table('gift_cards')->where('id', $id)->first();
        if (!$card) {
            return response()->json(['status' => 'error', 'message' => 'Gift card not found.'], 404);
        }

        $validated = $request->validate([
            'customer_id' => 'nullable|integer|exists:customers,id',
            'status' => 'nullable|in:active,inactive,disabled,expired,depleted',
            'expires_at' => 'nullable|date',
            'currency' => 'nullable|in:USD,KHR',
        ]);

        $update = ['updated_at' => now()];
        if (array_key_exists('customer_id', $validated)) {
            $update['customer_id'] = $validated['customer_id'];
        }
        if (isset($validated['status'])) {
            $update['status'] = $validated['status'];
        }
        if (array_key_exists('expires_at', $validated)) {
            $update['expires_at'] = $validated['expires_at'];
        }
        if (isset($validated['currency'])) {
            $update['currency'] = $validated['currency'];
        }

        DB::table('gift_cards')->where('id', $id)->update($update);
        AuditLogger::log($request, 'gift_card.updated', 'gift_card', (int) $id, "Updated gift card {$card->code}");

        return response()->json([
            'status' => 'success',
            'message' => 'Gift card updated.',
            'data' => DB::table('gift_cards')->where('id', $id)->first(),
        ]);
    }

    public function destroy(Request $request, $id)
    {
        $card = DB::table('gift_cards')->where('id', $id)->first();
        if (!$card) {
            return response()->json(['status' => 'error', 'message' => 'Gift card not found.'], 404);
        }

        DB::transaction(function () use ($id) {
            DB::table('gift_card_transactions')->where('gift_card_id', $id)->delete();
            DB::table('gift_cards')->where('id', $id)->delete();
        });

        AuditLogger::log($request, 'gift_card.deleted', 'gift_card', (int) $id, "Deleted gift card {$card->code}");

        return response()->json([
            'status' => 'success',
            'message' => 'Gift card deleted.',
        ]);
    }
}
