<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\AuditLogger;
use App\Services\MinioMediaService;
use App\Services\SecurityService;
use App\Support\RolePermissions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

class UserController extends Controller
{
    public function index(Request $request)
    {
        $role = $request->query('role');
        $search = $request->query('q');

        $query = DB::table('users as u')
            ->leftJoin('outlets as o', 'u.outlet_id', '=', 'o.id')
            ->leftJoin('employees as e', 'e.user_id', '=', 'u.id')
            ->leftJoin('departments as d', 'e.department_id', '=', 'd.id');

        if (!empty($role)) {
            $query->where('u.role', $role);
        }

        if (!empty($search)) {
            $query->where(function ($q) use ($search) {
                $q->where('u.name', 'like', "%{$search}%")
                  ->orWhere('u.email', 'like', "%{$search}%")
                  ->orWhere('e.employee_code', 'like', "%{$search}%");
            });
        }

        $users = $query->select(
                'u.id',
                'u.name',
                'u.email',
                'u.avatar_url',
                'u.role',
                'u.outlet_id',
                'u.is_active',
                'u.email_verified_at',
                'u.created_at',
                'u.updated_at',
                'o.name as outlet_name',
                'o.code as outlet_code',
                'e.id as employee_id',
                'e.employee_code',
                'e.designation as employee_designation',
                'd.name as department_name',
                DB::raw("CASE WHEN u.pin_code IS NOT NULL AND u.pin_code != '' THEN 1 ELSE 0 END as has_pin")
            )
            ->orderBy('u.id', 'desc')
            ->get()
            ->map(function ($u) {
                $u->has_pin = (bool) $u->has_pin;
                $u->capabilities = RolePermissions::capabilitiesFor($u->role);
                $u->biometrics_count = DB::getSchemaBuilder()->hasTable('user_biometrics')
                    ? DB::table('user_biometrics')->where('user_id', $u->id)->count()
                    : 0;
                return $u;
            });

        return response()->json([
            'status' => 'success',
            'data' => $users,
        ]);
    }

    public function show($id)
    {
        $u = DB::table('users as u')
            ->leftJoin('outlets as o', 'u.outlet_id', '=', 'o.id')
            ->leftJoin('employees as e', 'e.user_id', '=', 'u.id')
            ->leftJoin('departments as d', 'e.department_id', '=', 'd.id')
            ->where('u.id', $id)
            ->select(
                'u.id',
                'u.name',
                'u.email',
                'u.avatar_url',
                'u.role',
                'u.outlet_id',
                'u.is_active',
                'u.email_verified_at',
                'u.created_at',
                'u.updated_at',
                'o.name as outlet_name',
                'o.code as outlet_code',
                'e.id as employee_id',
                'e.employee_code',
                'e.designation as employee_designation',
                'd.name as department_name',
                DB::raw("CASE WHEN u.pin_code IS NOT NULL AND u.pin_code != '' THEN 1 ELSE 0 END as has_pin")
            )
            ->first();

        if (!$u) {
            return response()->json(['status' => 'error', 'message' => 'User not found.'], 404);
        }

        $u->has_pin = (bool) $u->has_pin;
        $u->capabilities = RolePermissions::capabilitiesFor($u->role);

        $biometrics = DB::getSchemaBuilder()->hasTable('user_biometrics')
            ? DB::table('user_biometrics')
                ->where('user_id', $u->id)
                ->select('id', 'credential_id', 'device_name', 'last_used_at', 'created_at')
                ->orderByDesc('id')
                ->get()
            : [];

        $auditLogs = DB::getSchemaBuilder()->hasTable('audit_logs')
            ? DB::table('audit_logs')
                ->where('user_id', $u->id)
                ->orderByDesc('id')
                ->limit(20)
                ->get()
            : [];

        return response()->json([
            'status' => 'success',
            'data' => [
                'user' => $u,
                'biometrics' => $biometrics,
                'recent_audit_logs' => $auditLogs,
            ],
        ]);
    }

    public function permissions()
    {
        return response()->json([
            'status' => 'success',
            'data' => RolePermissions::matrix(),
            'available_capabilities' => RolePermissions::ALL_CAPABILITIES,
        ]);
    }

    public function updatePermissions(Request $request, string $roleKey)
    {
        RolePermissions::ensureSeeded();

        $roleRow = DB::table('roles')->where('key', $roleKey)->first();
        if (!$roleRow) {
            return response()->json([
                'status' => 'error',
                'message' => 'Role not found.',
            ], 404);
        }

        $validated = $request->validate([
            'name' => 'sometimes|string|max:100',
            'capabilities' => 'required|array',
            'capabilities.*' => ['string', Rule::in(RolePermissions::ALL_CAPABILITIES)],
        ]);

        $capabilities = array_values(array_unique($validated['capabilities']));

        if ($roleKey === 'super_admin') {
            $capabilities = RolePermissions::ALL_CAPABILITIES;
        }

        DB::table('roles')->where('key', $roleKey)->update([
            'name' => $validated['name'] ?? $roleRow->name,
            'capabilities' => json_encode($capabilities),
            'updated_at' => now(),
        ]);

        AuditLogger::log(
            $request,
            'roles.permissions_updated',
            'roles',
            $roleRow->id,
            "Updated permissions for role {$roleKey}"
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Role permissions updated.',
            'data' => RolePermissions::matrix(),
            'available_capabilities' => RolePermissions::ALL_CAPABILITIES,
        ]);
    }

    public function storeRole(Request $request)
    {
        RolePermissions::ensureSeeded();

        $validated = $request->validate([
            'key' => ['required', 'string', 'max:64', 'regex:/^[a-z][a-z0-9_]*$/', 'unique:roles,key'],
            'name' => 'required|string|max:100',
            'capabilities' => 'required|array',
            'capabilities.*' => ['string', Rule::in(RolePermissions::ALL_CAPABILITIES)],
        ]);

        $capabilities = array_values(array_unique($validated['capabilities']));

        $roleId = DB::table('roles')->insertGetId([
            'key' => $validated['key'],
            'name' => $validated['name'],
            'capabilities' => json_encode($capabilities),
            'is_system' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        AuditLogger::log(
            $request,
            'roles.created',
            'roles',
            $roleId,
            "Created custom role {$validated['key']}"
        );

        return response()->json([
            'status' => 'success',
            'message' => "Custom role '{$validated['name']}' created.",
            'data' => RolePermissions::matrix(),
            'available_capabilities' => RolePermissions::ALL_CAPABILITIES,
        ], 201);
    }

    public function destroyRole(Request $request, string $roleKey)
    {
        RolePermissions::ensureSeeded();

        $roleRow = DB::table('roles')->where('key', $roleKey)->first();
        if (!$roleRow) {
            return response()->json([
                'status' => 'error',
                'message' => 'Role not found.',
            ], 404);
        }

        if ($roleRow->is_system) {
            return response()->json([
                'status' => 'error',
                'message' => 'Built-in system roles cannot be deleted.',
            ], 400);
        }

        $assignedUsers = DB::table('users')->where('role', $roleKey)->count();
        if ($assignedUsers > 0) {
            return response()->json([
                'status' => 'error',
                'message' => "Cannot delete role while {$assignedUsers} user(s) are still assigned to it.",
            ], 400);
        }

        DB::table('roles')->where('id', $roleRow->id)->delete();

        AuditLogger::log(
            $request,
            'roles.deleted',
            'roles',
            $roleRow->id,
            "Deleted custom role {$roleKey}"
        );

        return response()->json([
            'status' => 'success',
            'message' => "Custom role '{$roleRow->name}' deleted.",
            'data' => RolePermissions::matrix(),
            'available_capabilities' => RolePermissions::ALL_CAPABILITIES,
        ]);
    }

    public function store(Request $request)
    {
        $allowedRoles = RolePermissions::roleKeys();

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:255|unique:users,email',
            'avatar_url' => 'nullable|string|max:500',
            'password' => 'required|string|min:6',
            'role' => ['required', 'string', Rule::in($allowedRoles)],
            'outlet_id' => 'nullable|integer',
            'pin_code' => 'nullable|string|max:10',
        ]);

        if (!MinioMediaService::isAllowedUrl($validated['avatar_url'] ?? null)) {
            return response()->json([
                'status' => 'error',
                'message' => 'User profile photos must be uploaded to MinIO storage.',
            ], 422);
        }

        if ($pwErr = SecurityService::validatePasswordStrength($validated['password'])) {
            return response()->json(['status' => 'error', 'message' => $pwErr], 422);
        }

        $userId = DB::table('users')->insertGetId([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'avatar_url' => $validated['avatar_url'] ?? null,
            'password' => Hash::make($validated['password']),
            'pin_code' => !empty($validated['pin_code']) ? Hash::make($validated['pin_code']) : null,
            'role' => $validated['role'],
            'outlet_id' => $validated['outlet_id'] ?? 1,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'User account created successfully.',
            'data' => ['id' => $userId],
        ], 201);
    }

    public function update(Request $request, $id)
    {
        $allowedRoles = RolePermissions::roleKeys();

        $validated = $request->validate([
            'name' => 'sometimes|string|max:255',
            'email' => ['sometimes', 'email', 'max:255', Rule::unique('users')->ignore($id)],
            'avatar_url' => 'sometimes|nullable|string|max:500',
            'password' => 'nullable|string|min:6',
            'role' => ['sometimes', 'string', Rule::in($allowedRoles)],
            'outlet_id' => 'sometimes|nullable|integer',
            'pin_code' => 'sometimes|nullable|string|max:10',
            'is_active' => 'sometimes|boolean',
        ]);

        if (array_key_exists('avatar_url', $validated) && !MinioMediaService::isAllowedUrl($validated['avatar_url'])) {
            return response()->json([
                'status' => 'error',
                'message' => 'User profile photos must be uploaded to MinIO storage.',
            ], 422);
        }

        $existing = DB::table('users')->where('id', $id)->first();

        $updateData = [];
        if (isset($validated['name'])) $updateData['name'] = $validated['name'];
        if (isset($validated['email'])) $updateData['email'] = $validated['email'];
        if (array_key_exists('avatar_url', $validated)) $updateData['avatar_url'] = $validated['avatar_url'];
        if (isset($validated['role'])) $updateData['role'] = $validated['role'];
        if (array_key_exists('outlet_id', $validated)) $updateData['outlet_id'] = $validated['outlet_id'];
        if (array_key_exists('pin_code', $validated)) {
            $updateData['pin_code'] = !empty($validated['pin_code']) ? Hash::make($validated['pin_code']) : null;
        }
        if (isset($validated['is_active'])) $updateData['is_active'] = $validated['is_active'];
        if (!empty($validated['password'])) {
            if ($pwErr = SecurityService::validatePasswordStrength($validated['password'])) {
                return response()->json(['status' => 'error', 'message' => $pwErr], 422);
            }
            $updateData['password'] = Hash::make($validated['password']);
        }
        $updateData['updated_at'] = now();

        DB::table('users')->where('id', $id)->update($updateData);

        if (
            $existing &&
            array_key_exists('avatar_url', $validated) &&
            $existing->avatar_url &&
            $existing->avatar_url !== $validated['avatar_url']
        ) {
            MinioMediaService::deleteByUrlOrKey($existing->avatar_url);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'User account updated successfully.',
        ]);
    }

    public function resetPassword(Request $request, $id)
    {
        $validated = $request->validate([
            'new_password' => 'required|string|min:6',
        ]);

        if ($pwErr = SecurityService::validatePasswordStrength($validated['new_password'])) {
            return response()->json(['status' => 'error', 'message' => $pwErr], 422);
        }

        DB::table('users')->where('id', $id)->update([
            'password' => Hash::make($validated['new_password']),
            'updated_at' => now(),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'User password reset successfully.',
        ]);
    }

    public function verifyPin(Request $request)
    {
        $validated = $request->validate([
            'pin_code' => 'required|string',
        ]);

        $rateKey = 'verify_pin:' . ($request->user()?->id ?? 0) . '|' . $request->ip();
        if ($retryAfter = SecurityService::checkRateLimit($rateKey)) {
            return response()->json([
                'status' => 'error',
                'message' => "Too many failed supervisor PIN attempts. Try again in {$retryAfter} seconds.",
                'retry_after' => $retryAfter,
            ], 429);
        }

        $supervisors = DB::table('users')
            ->whereNotNull('pin_code')
            ->where('is_active', true)
            ->whereIn('role', ['super_admin', 'admin', 'outlet_manager', 'supervisor'])
            ->get();

        $supervisor = $supervisors->first(function ($candidate) use ($validated) {
            return Hash::check($validated['pin_code'], (string) $candidate->pin_code);
        });

        if (!$supervisor) {
            SecurityService::recordFailure($rateKey, $request, 'auth.pin_failed', 'Invalid supervisor override PIN attempt');
            return response()->json([
                'status' => 'error',
                'message' => 'Invalid authorization PIN code or unauthorized role.',
            ], 403);
        }

        SecurityService::clearFailures($rateKey);

        return response()->json([
            'status' => 'success',
            'message' => 'PIN authorized successfully.',
            'data' => [
                'user_id' => $supervisor->id,
                'user_name' => $supervisor->name,
                'role' => $supervisor->role,
            ],
        ]);
    }

    public function destroy($id)
    {
        DB::table('users')->where('id', $id)->update([
            'is_active' => false,
            'updated_at' => now(),
        ]);

        // Immediately revoke active tokens for the deactivated user
        DB::table('personal_access_tokens')->where('tokenable_id', (int) $id)->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'User account deactivated.',
        ]);
    }
}
