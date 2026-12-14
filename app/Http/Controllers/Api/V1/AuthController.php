<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\SecurityService;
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

        $rateKey = 'login:' . strtolower(trim((string) $request->email)) . '|' . $request->ip();
        if ($retryAfter = SecurityService::checkRateLimit($rateKey)) {
            return response()->json([
                'status' => 'error',
                'message' => "Too many failed login attempts. Try again in {$retryAfter} seconds.",
                'retry_after' => $retryAfter,
            ], 429);
        }

        $user = User::where('email', $request->email)->first();

        if (!$user || !Hash::check($request->password, $user->password)) {
            SecurityService::recordFailure($rateKey, $request, 'auth.login_failed', "Failed login for {$request->email}");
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

        SecurityService::clearFailures($rateKey);

        if (SecurityService::singleSessionOnly()) {
            $user->tokens()->delete();
        }

        $token = $user->createToken('pos_token', ['*'], SecurityService::tokenExpiration())->plainTextToken;
        $userData = $user->toArray();
        $userData['has_pin'] = !empty($user->pin_code);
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
        $userData['has_pin'] = !empty($user->pin_code);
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

        $rateKey = 'pin_login:' . $request->ip();
        if ($retryAfter = SecurityService::checkRateLimit($rateKey)) {
            return response()->json([
                'status' => 'error',
                'message' => "Too many failed PIN attempts. Try again in {$retryAfter} seconds.",
                'retry_after' => $retryAfter,
            ], 429);
        }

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
            SecurityService::recordFailure($rateKey, $request, 'auth.pin_failed', 'Invalid terminal PIN login attempt');
            return response()->json([
                'status' => 'error',
                'message' => 'Invalid terminal PIN code.',
            ], 401);
        }

        SecurityService::clearFailures($rateKey);
        if (SecurityService::singleSessionOnly()) {
            $matchedUser->tokens()->delete();
        }

        $token = $matchedUser->createToken('pos_pin_token', ['*'], SecurityService::tokenExpiration())->plainTextToken;
        $userData = $matchedUser->toArray();
        $userData['has_pin'] = true;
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

        $rateKey = 'biometric:' . $request->ip();
        if ($retryAfter = SecurityService::checkRateLimit($rateKey)) {
            return response()->json([
                'status' => 'error',
                'message' => "Too many failed biometric attempts. Try again in {$retryAfter} seconds.",
                'retry_after' => $retryAfter,
            ], 429);
        }

        $record = DB::table('user_biometrics')
            ->where('credential_id', $validated['credential_id'])
            ->first();

        if (!$record) {
            SecurityService::recordFailure($rateKey, $request, 'auth.login_failed', 'Unrecognized biometric credential');
            return response()->json([
                'status' => 'error',
                'message' => 'Biometric credential not recognized.',
            ], 401);
        }

        $user = User::where('id', $record->user_id)->where('is_active', true)->first();
        if (!$user) {
            SecurityService::recordFailure($rateKey, $request, 'auth.login_failed', 'Inactive user biometric login attempt');
            return response()->json([
                'status' => 'error',
                'message' => 'User account is inactive.',
            ], 403);
        }

        SecurityService::clearFailures($rateKey);

        DB::table('user_biometrics')
            ->where('id', $record->id)
            ->update(['last_used_at' => now(), 'updated_at' => now()]);

        if (SecurityService::singleSessionOnly()) {
            $user->tokens()->delete();
        }

        $token = $user->createToken('pos_biometric_token', ['*'], SecurityService::tokenExpiration())->plainTextToken;
        $userData = $user->toArray();
        $userData['has_pin'] = !empty($user->pin_code);
        $userData['capabilities'] = RolePermissions::capabilitiesFor($user->role);

        return response()->json([
            'status' => 'success',
            'user' => $userData,
            'token' => $token,
        ]);
    }

    /**
     * List active Sanctum sessions (all users for admin/super_admin when scope=all, otherwise own sessions).
     */
    public function listSessions(Request $request)
    {
        $user = $request->user();
        $currentToken = $user->currentAccessToken();
        $currentTokenId = $currentToken instanceof \Laravel\Sanctum\PersonalAccessToken ? $currentToken->id : null;
        $isAdmin = in_array($user->role, ['super_admin', 'admin'], true);
        $showAll = $isAdmin && $request->query('scope') === 'all';

        $query = DB::table('personal_access_tokens as pat')
            ->join('users as u', function ($join) {
                $join->on('pat.tokenable_id', '=', 'u.id')
                    ->where('pat.tokenable_type', '=', User::class);
            })
            ->select(
                'pat.id',
                'pat.name as token_name',
                'pat.last_used_at',
                'pat.expires_at',
                'pat.created_at',
                'u.id as user_id',
                'u.name as user_name',
                'u.email as user_email',
                'u.role as user_role'
            )
            ->orderByDesc('pat.id')
            ->limit(100);

        if (!$showAll) {
            $query->where('pat.tokenable_id', $user->id);
        }

        $sessions = $query->get()->map(function ($row) use ($currentTokenId) {
            $row->is_current = $currentTokenId !== null && (int) $row->id === (int) $currentTokenId;
            return $row;
        });

        return response()->json([
            'status' => 'success',
            'data' => $sessions,
        ]);
    }

    public function revokeSession(Request $request, $id)
    {
        $user = $request->user();
        $isAdmin = in_array($user->role, ['super_admin', 'admin'], true);

        $query = DB::table('personal_access_tokens')->where('id', (int) $id);
        if (!$isAdmin) {
            $query->where('tokenable_id', $user->id);
        }

        $deleted = $query->delete();
        if (!$deleted) {
            return response()->json(['status' => 'error', 'message' => 'Session not found.'], 404);
        }

        AuditLogger::log($request, 'security.session_revoked', 'session', (int) $id, "Revoked session token #{$id}");

        return response()->json([
            'status' => 'success',
            'message' => 'Session revoked successfully.',
        ]);
    }

    public function revokeAllOtherSessions(Request $request)
    {
        $user = $request->user();
        $currentToken = $user->currentAccessToken();
        $currentTokenId = $currentToken instanceof \Laravel\Sanctum\PersonalAccessToken ? $currentToken->id : null;
        $isAdmin = in_array($user->role, ['super_admin', 'admin'], true);
        $scopeAll = $isAdmin && $request->input('scope') === 'all';

        $query = DB::table('personal_access_tokens');
        if (!$scopeAll) {
            $query->where('tokenable_id', $user->id);
        }
        if ($currentTokenId) {
            $query->where('id', '!=', $currentTokenId);
        }

        $count = $query->delete();
        AuditLogger::log(
            $request,
            'security.sessions_revoked_bulk',
            'security',
            null,
            "Revoked {$count} other active session(s)" . ($scopeAll ? ' across all users' : '')
        );

        return response()->json([
            'status' => 'success',
            'message' => "Revoked {$count} active session(s).",
            'data' => ['revoked_count' => $count],
        ]);
    }

    public function securityAlerts(Request $request)
    {
        $rows = DB::table('audit_logs as a')
            ->leftJoin('users as u', 'a.user_id', '=', 'u.id')
            ->whereIn('a.action', [
                'auth.login_failed',
                'auth.pin_failed',
                'auth.lockout',
                'security.ip_blocked',
                'security.session_revoked',
                'security.sessions_revoked_bulk',
                'override.approved',
                'override.rejected',
            ])
            ->select('a.id', 'a.action', 'a.ip_address', 'a.new_values', 'a.created_at', 'u.name as user_name')
            ->orderByDesc('a.id')
            ->limit(30)
            ->get()
            ->map(function ($r) {
                $decoded = $r->new_values ? json_decode($r->new_values, true) : null;
                return [
                    'id' => $r->id,
                    'action' => $r->action,
                    'user_name' => $r->user_name,
                    'ip_address' => $r->ip_address,
                    'description' => is_array($decoded) ? ($decoded['description'] ?? null) : null,
                    'created_at' => $r->created_at,
                ];
            });

        return response()->json([
            'status' => 'success',
            'data' => $rows,
        ]);
    }
}
