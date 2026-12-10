<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class OverrideController extends Controller
{
    public function createRequest(Request $request)
    {
        $validated = $request->validate([
            'action' => 'nullable|string|max:64',
            'reason' => 'nullable|string|max:255',
        ]);

        $token = Str::random(32);
        $expiresAt = now()->addMinutes(5);

        $id = DB::table('override_requests')->insertGetId([
            'token' => $token,
            'action' => $validated['action'] ?? 'discount_override',
            'reason' => $validated['reason'] ?? null,
            'requested_by' => $request->user()->id,
            'status' => 'pending',
            'expires_at' => $expiresAt,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json([
            'status' => 'success',
            'data' => DB::table('override_requests')->where('id', $id)->first(),
        ], 201);
    }

    public function status($token)
    {
        $row = DB::table('override_requests as o')
            ->leftJoin('users as u', 'o.requested_by', '=', 'u.id')
            ->select('o.*', 'u.name as requested_by_name')
            ->where('o.token', $token)
            ->first();

        if (!$row) {
            return response()->json(['status' => 'error', 'message' => 'Override request not found.'], 404);
        }

        if ($row->status === 'pending' && now()->greaterThan($row->expires_at)) {
            DB::table('override_requests')->where('id', $row->id)->update([
                'status' => 'expired',
                'updated_at' => now(),
            ]);
            $row->status = 'expired';
        }

        return response()->json([
            'status' => 'success',
            'data' => $row,
        ]);
    }

    public function approve(Request $request, $token)
    {
        $user = $request->user();
        $allowedRoles = ['super_admin', 'admin', 'outlet_manager', 'supervisor'];
        if (!in_array($user->role, $allowedRoles, true)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Only a supervisor, manager, or admin can approve override requests.',
            ], 403);
        }

        $row = DB::table('override_requests')->where('token', $token)->first();
        if (!$row) {
            return response()->json(['status' => 'error', 'message' => 'Override request not found.'], 404);
        }

        if ($row->status !== 'pending') {
            return response()->json(['status' => 'error', 'message' => "Request is already {$row->status}."], 422);
        }

        if (now()->greaterThan($row->expires_at)) {
            DB::table('override_requests')->where('id', $row->id)->update(['status' => 'expired', 'updated_at' => now()]);
            return response()->json(['status' => 'error', 'message' => 'Override request has expired.'], 422);
        }

        $decision = $request->input('decision', 'approved') === 'rejected' ? 'rejected' : 'approved';

        DB::table('override_requests')->where('id', $row->id)->update([
            'status' => $decision,
            'approved_by' => $user->id,
            'approved_by_name' => $user->name,
            'approved_by_role' => $user->role,
            'updated_at' => now(),
        ]);

        AuditLogger::log($request, "override.{$decision}", 'override_request', $row->id, "{$user->name} {$decision} {$row->action}");

        return response()->json([
            'status' => 'success',
            'message' => "Override request {$decision}.",
            'data' => DB::table('override_requests')->where('id', $row->id)->first(),
        ]);
    }
}
