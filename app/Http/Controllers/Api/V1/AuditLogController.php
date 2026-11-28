<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AuditLogController extends Controller
{
    public function index(Request $request)
    {
        $query = DB::table('audit_logs as a')
            ->leftJoin('users as u', 'a.user_id', '=', 'u.id')
            ->select(
                'a.id',
                'a.user_id',
                'u.name as user_name',
                'a.action',
                'a.auditable_type as entity_type',
                'a.auditable_id as entity_id',
                'a.new_values',
                'a.ip_address',
                'a.created_at'
            );

        if ($request->filled('action')) {
            $query->where('a.action', $request->action);
        }

        if ($request->filled('q')) {
            $q = $request->q;
            $query->where(function ($sub) use ($q) {
                $sub->where('u.name', 'like', "%{$q}%")
                    ->orWhere('a.action', 'like', "%{$q}%")
                    ->orWhere('a.new_values', 'like', "%{$q}%");
            });
        }

        $rows = $query->orderByDesc('a.id')->limit(200)->get()->map(function ($row) {
            $decoded = $row->new_values ? json_decode($row->new_values, true) : null;
            $row->description = is_array($decoded) && isset($decoded['description'])
                ? $decoded['description']
                : ($row->new_values ?? null);
            unset($row->new_values);
            return $row;
        });

        return response()->json([
            'status' => 'success',
            'data' => $rows,
        ]);
    }
}
