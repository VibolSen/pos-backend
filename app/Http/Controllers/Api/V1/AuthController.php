<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\RolePermissions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function login(Request $request)
    {
        $request->validate([
            'email' => 'required|email',
            'password' => 'required',
        ]);

        $user = User::where('email', $request->email)->first();

        if (!$user || !Hash::check($request->password, $user->password)) {
            throw ValidationException::withMessages([
                'email' => ['The provided credentials are incorrect.'],
            ]);
        }

        if (!$user->is_active) {
            return response()->json([
                'status' => 'error',
                'message' => 'Your account has been deactivated. Please contact an administrator.',
            ], 403);
        }

        $token = $user->createToken('pos_token')->plainTextToken;
        $userData = $user->toArray();
        $userData['capabilities'] = RolePermissions::capabilitiesFor($user->role);

        return response()->json([
            'status' => 'success',
            'user' => $userData,
            'token' => $token,
        ]);
    }

    public function me(Request $request)
    {
        $user = $request->user();
        $userData = $user->toArray();
        $userData['capabilities'] = RolePermissions::capabilitiesFor($user->role);

        return response()->json([
            'status' => 'success',
            'user' => $userData,
        ]);
    }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Logged out successfully',
        ]);
    }

    /**
     * Fast terminal login / cashier switch via encrypted PIN code.
     */
    public function pinLogin(Request $request)
    {
        $validated = $request->validate([
            'pin_code' => 'required|string|min:4|max:10',
            'outlet_id' => 'nullable|integer',
        ]);

        $query = User::where('is_active', true)->whereNotNull('pin_code');
        if (!empty($validated['outlet_id'])) {
            $query->where('outlet_id', (int) $validated['outlet_id']);
        }

        $matchedUser = null;
        foreach ($query->get() as $candidate) {
            if (Hash::check($validated['pin_code'], (string) $candidate->pin_code)) {
                $matchedUser = $candidate;
                break;
            }
        }

        if (!$matchedUser) {
            return response()->json([
                'status' => 'error',
                'message' => 'Invalid terminal PIN code.',
            ], 401);
        }

        $token = $matchedUser->createToken('pos_pin_token')->plainTextToken;
        $userData = $matchedUser->toArray();
        $userData['capabilities'] = RolePermissions::capabilitiesFor($matchedUser->role);

        return response()->json([
            'status' => 'success',
            'user' => $userData,
            'token' => $token,
        ]);
    }

    /**
     * Register a WebAuthn / Biometric credential for fast terminal unlock.
     */
    public function registerBiometric(Request $request)
    {
        $validated = $request->validate([
            'credential_id' => 'required|string|max:255',
            'public_key' => 'required|string',
            'device_name' => 'nullable|string|max:120',
        ]);

        $user = $request->user();
        $exists = DB::table('user_biometrics')->where('credential_id', $validated['credential_id'])->exists();
        if ($exists) {
            DB::table('user_biometrics')
                ->where('credential_id', $validated['credential_id'])
                ->update([
                    'user_id' => $user->id,
                    'public_key' => $validated['public_key'],
                    'device_name' => $validated['device_name'] ?? 'Terminal Device',
                    'updated_at' => now(),
                ]);
        } else {
            DB::table('user_biometrics')->insert([
                'user_id' => $user->id,
                'credential_id' => $validated['credential_id'],
                'public_key' => $validated['public_key'],
                'device_name' => $validated['device_name'] ?? 'Terminal Device',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Biometric credential registered.',
        ], 201);
    }

    public function listBiometrics(Request $request)
    {
        $rows = DB::table('user_biometrics')
            ->where('user_id', $request->user()->id)
            ->select('id', 'credential_id', 'device_name', 'last_used_at', 'created_at')
            ->orderByDesc('id')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $rows,
        ]);
    }

    public function deleteBiometric(Request $request, $id)
    {
        $deleted = DB::table('user_biometrics')
            ->where('id', $id)
            ->where('user_id', $request->user()->id)
            ->delete();

        if (!$deleted) {
            return response()->json([
                'status' => 'error',
                'message' => 'Biometric device not found.',
            ], 404);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Biometric device revoked.',
        ]);
    }

    /**
     * Fast terminal login using a registered biometric / WebAuthn credential ID.
     */
    public function biometricLogin(Request $request)
    {
        $validated = $request->validate([
            'credential_id' => 'required|string|max:255',
        ]);

        $record = DB::table('user_biometrics')
            ->where('credential_id', $validated['credential_id'])
            ->first();

        if (!$record) {
            return response()->json([
                'status' => 'error',
                'message' => 'Biometric credential not recognized.',
            ], 401);
        }

        $user = User::where('id', $record->user_id)->where('is_active', true)->first();
        if (!$user) {
            return response()->json([
                'status' => 'error',
                'message' => 'User account is inactive.',
            ], 403);
        }

        DB::table('user_biometrics')
            ->where('id', $record->id)
            ->update(['last_used_at' => now(), 'updated_at' => now()]);

        $token = $user->createToken('pos_biometric_token')->plainTextToken;
        $userData = $user->toArray();
        $userData['capabilities'] = RolePermissions::capabilitiesFor($user->role);

        return response()->json([
            'status' => 'success',
            'user' => $userData,
            'token' => $token,
        ]);
    }
}
