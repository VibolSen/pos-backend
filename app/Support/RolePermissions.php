<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class RolePermissions
{
    public const ALL_CAPABILITIES = [
        'sales.create',
        'sales.discount',
        'sales.void',
        'sales.refund',
        'catalog.view',
        'catalog.manage',
        'inventory.adjust',
        'inventory.transfer',
        'inventory.count',
        'reports.view',
        'expenses.view',
        'reconciliation.manage',
        'receipts.print',
        'shifts.manage',
        'operations.manage',
        'orders.place',
        'profile.manage',
        'users.manage',
        'settings.manage',
    ];

    public const DEFAULT_ROLES = [
        'super_admin' => [
            'name' => 'Super Admin',
            'capabilities' => self::ALL_CAPABILITIES,
        ],
        'admin' => [
            'name' => 'Administrator',
            'capabilities' => [
                'sales.create',
                'sales.discount',
                'sales.void',
                'sales.refund',
                'catalog.view',
                'catalog.manage',
                'inventory.adjust',
                'inventory.transfer',
                'inventory.count',
                'reports.view',
                'expenses.view',
                'operations.manage',
                'users.manage',
                'settings.manage',
            ],
        ],
        'outlet_manager' => [
            'name' => 'Outlet Manager',
            'capabilities' => [
                'sales.create',
                'sales.discount',
                'sales.void',
                'sales.refund',
                'catalog.view',
                'catalog.manage',
                'inventory.adjust',
                'inventory.transfer',
                'reports.view',
                'expenses.view',
                'operations.manage',
                'settings.manage',
            ],
        ],
        'supervisor' => [
            'name' => 'Supervisor',
            'capabilities' => [
                'sales.create',
                'sales.discount',
                'sales.void',
                'sales.refund',
                'catalog.view',
                'inventory.count',
            ],
        ],
        'cashier' => [
            'name' => 'Cashier',
            'capabilities' => [
                'sales.create',
                'receipts.print',
                'shifts.manage',
            ],
        ],
        'inventory_clerk' => [
            'name' => 'Inventory Clerk',
            'capabilities' => [
                'catalog.view',
                'catalog.manage',
                'inventory.adjust',
                'inventory.transfer',
                'inventory.count',
            ],
        ],
        'accountant' => [
            'name' => 'Accountant',
            'capabilities' => [
                'reports.view',
                'reconciliation.manage',
                'expenses.view',
            ],
        ],
        'customer' => [
            'name' => 'Customer',
            'capabilities' => [
                'catalog.view',
                'orders.place',
                'profile.manage',
            ],
        ],
    ];

    public static function ensureSeeded(): void
    {
        if (!Schema::hasTable('roles')) {
            return;
        }

        if (DB::table('roles')->count() > 0) {
            return;
        }

        $now = now();
        $rows = [];
        foreach (self::DEFAULT_ROLES as $key => $info) {
            $rows[] = [
                'key' => $key,
                'name' => $info['name'],
                'capabilities' => json_encode(array_values($info['capabilities'])),
                'is_system' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        DB::table('roles')->insert($rows);
    }

    public static function matrix(): array
    {
        if (!Schema::hasTable('roles')) {
            return self::DEFAULT_ROLES;
        }

        self::ensureSeeded();

        $rows = DB::table('roles')->orderBy('id')->get();
        $matrix = [];
        foreach ($rows as $row) {
            $caps = json_decode((string) $row->capabilities, true);
            $matrix[$row->key] = [
                'name' => $row->name,
                'capabilities' => is_array($caps) ? array_values($caps) : [],
                'is_system' => (bool) $row->is_system,
            ];
        }

        return $matrix;
    }

    public static function capabilitiesFor(?string $roleKey): array
    {
        if (!$roleKey) {
            return [];
        }

        if ($roleKey === 'super_admin') {
            return self::ALL_CAPABILITIES;
        }

        if (!Schema::hasTable('roles')) {
            return self::DEFAULT_ROLES[$roleKey]['capabilities'] ?? [];
        }

        self::ensureSeeded();

        $row = DB::table('roles')->where('key', $roleKey)->first();
        if (!$row) {
            return [];
        }

        $caps = json_decode((string) $row->capabilities, true);
        return is_array($caps) ? array_values($caps) : [];
    }

    public static function roleKeys(): array
    {
        if (!Schema::hasTable('roles')) {
            return array_keys(self::DEFAULT_ROLES);
        }

        self::ensureSeeded();
        return DB::table('roles')->orderBy('id')->pluck('key')->toArray();
    }

    public static function hasAny(?string $roleKey, array $required): bool
    {
        if (!$roleKey) {
            return false;
        }

        if ($roleKey === 'super_admin') {
            return true;
        }

        $caps = self::capabilitiesFor($roleKey);
        foreach ($required as $cap) {
            if (in_array($cap, $caps, true)) {
                return true;
            }
        }

        return false;
    }
}
