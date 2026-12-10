<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CustomerController extends Controller
{
    public function index(Request $request)
    {
        $search = $request->query('q');

        $query = DB::table('customers');

        if (!empty($search)) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('phone', 'like', "%{$search}%")
                  ->orWhere('email', 'like', "%{$search}%")
                  ->orWhere('code', 'like', "%{$search}%");
            });
        }

        $customers = $query->orderBy('name', 'asc')->get();

        return response()->json([
            'status' => 'success',
            'data' => $customers,
        ]);
    }

    public function show($id)
    {
        $customer = DB::table('customers')->where('id', $id)->first();
        if (!$customer) {
            return response()->json(['status' => 'error', 'message' => 'Customer not found.'], 404);
        }

        $sales = DB::table('sales as s')
            ->leftJoin('outlets as o', 's.outlet_id', '=', 'o.id')
            ->where('s.customer_id', $id)
            ->select('s.id', 's.receipt_number', 's.grand_total', 's.currency', 's.status', 's.created_at', 'o.name as outlet_name')
            ->orderByDesc('s.id')
            ->limit(20)
            ->get();

        $giftCards = DB::getSchemaBuilder()->hasTable('gift_cards')
            ? DB::table('gift_cards')
                ->where('customer_id', $id)
                ->orderByDesc('id')
                ->get()
            : [];

        return response()->json([
            'status' => 'success',
            'data' => [
                'customer' => $customer,
                'sales' => $sales,
                'gift_cards' => $giftCards,
            ],
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'nullable|email|max:255',
            'phone' => 'nullable|string|max:50',
            'address' => 'nullable|string|max:500',
            'marketing_consent' => 'nullable|boolean',
        ]);

        $code = 'CUST-' . strtoupper(substr(uniqid(), -6));
        $consent = (bool) ($validated['marketing_consent'] ?? false);

        $id = DB::table('customers')->insertGetId([
            'name' => $validated['name'],
            'code' => $code,
            'email' => $validated['email'] ?? null,
            'phone' => $validated['phone'] ?? null,
            'address' => $validated['address'] ?? null,
            'loyalty_points' => 0,
            'total_spent' => 0,
            'is_active' => true,
            'marketing_consent' => $consent,
            'marketing_consent_at' => $consent ? now() : null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Customer account created successfully.',
            'data' => ['id' => $id],
        ], 201);
    }

    public function update(Request $request, $id)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'nullable|email|max:255',
            'phone' => 'nullable|string|max:50',
            'address' => 'nullable|string|max:500',
            'loyalty_points' => 'nullable|integer',
            'marketing_consent' => 'nullable|boolean',
        ]);

        $updateData = [
            'name' => $validated['name'],
            'email' => $validated['email'] ?? null,
            'phone' => $validated['phone'] ?? null,
            'address' => $validated['address'] ?? null,
            'updated_at' => now(),
        ];

        if (isset($validated['loyalty_points'])) {
            $updateData['loyalty_points'] = $validated['loyalty_points'];
        }
        if (array_key_exists('marketing_consent', $validated)) {
            $consent = (bool) $validated['marketing_consent'];
            $updateData['marketing_consent'] = $consent;
            $updateData['marketing_consent_at'] = $consent ? now() : null;
        }

        DB::table('customers')->where('id', $id)->update($updateData);

        return response()->json([
            'status' => 'success',
            'message' => 'Customer profile updated successfully.',
        ]);
    }

    public function destroy($id)
    {
        DB::table('customers')->where('id', $id)->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Customer profile deleted.',
        ]);
    }
}
