<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AuditLogger
{
    public static function log(
        ?Request $request,
        string $action,
        ?string $entityType = null,
        ?int $entityId = null,
        ?string $description = null
    ): void {
        $user = $request?->user();
        DB::table('audit_logs')->insert([
            'user_id' => $user?->id,
            'outlet_id' => $user?->outlet_id,
            'action' => $action,
            'auditable_type' => $entityType,
            'auditable_id' => $entityId,
            'new_values' => $description ? json_encode(['description' => $description]) : null,
            'ip_address' => $request?->ip(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
