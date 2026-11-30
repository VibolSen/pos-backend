<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class SettingsController extends Controller
{
    private const DEFAULTS = [
        'store_name' => 'POS Store',
        'tax_rate' => '0',
        'khr_exchange_rate' => '4100',
        'loyalty_earn_rate' => '1',
        'loyalty_redeem_rate' => '0.05',
        'receipt_header' => 'Thank you for shopping!',
        'receipt_footer' => 'Please come again!',
        'language' => 'en',
        'background_color' => 'default',
    ];

    public function index()
    {
        $rows = DB::table('settings')->pluck('value', 'key')->toArray();
        $merged = array_merge(self::DEFAULTS, $rows);

        return response()->json([
            'status' => 'success',
            'data' => $merged,
        ]);
    }

    public function update(Request $request)
    {
        $validated = $request->validate([
            'store_name' => 'nullable|string|max:255',
            'tax_rate' => 'nullable|numeric|min:0|max:100',
            'khr_exchange_rate' => 'nullable|numeric|min:1',
            'loyalty_earn_rate' => 'nullable|numeric|min:0',
            'loyalty_redeem_rate' => 'nullable|numeric|min:0',
            'receipt_header' => 'nullable|string|max:500',
            'receipt_footer' => 'nullable|string|max:500',
            'language' => 'nullable|in:en,km',
            'background_color' => 'nullable|string|max:32',
        ]);

        foreach ($validated as $key => $value) {
            if ($value === null) {
                continue;
            }
            $exists = DB::table('settings')->where('key', $key)->exists();
            if ($exists) {
                DB::table('settings')->where('key', $key)->update([
                    'value' => (string) $value,
                    'updated_at' => now(),
                ]);
            } else {
                DB::table('settings')->insert([
                    'key' => $key,
                    'value' => (string) $value,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        $rows = DB::table('settings')->pluck('value', 'key')->toArray();
        AuditLogger::log($request, 'settings.updated', 'settings', null, 'System settings updated');

        return response()->json([
            'status' => 'success',
            'message' => 'Settings saved.',
            'data' => array_merge(self::DEFAULTS, $rows),
        ]);
    }

    public function updateProfile(Request $request)
    {
        $user = $request->user();

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => "required|email|max:255|unique:users,email,{$user->id}",
            'new_password' => 'nullable|string|min:6',
        ]);

        $update = [
            'name' => $validated['name'],
            'email' => $validated['email'],
            'updated_at' => now(),
        ];

        if (!empty($validated['new_password'])) {
            $update['password'] = Hash::make($validated['new_password']);
        }

        DB::table('users')->where('id', $user->id)->update($update);

        return response()->json([
            'status' => 'success',
            'message' => 'Profile updated successfully.',
            'data' => DB::table('users')
                ->select('id', 'name', 'email', 'role', 'outlet_id', 'is_active')
                ->where('id', $user->id)
                ->first(),
        ]);
    }
}
