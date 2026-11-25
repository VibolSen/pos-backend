<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        // 1. Outlet & Register First (idempotent)
        DB::table('outlets')->updateOrInsert(
            ['code' => 'PP-01'],
            [
                'name' => 'Phnom Penh Main Outlet',
                'address' => 'Monivong Blvd, Phnom Penh',
                'phone' => '+855 23 123 456',
                'is_active' => true,
                'updated_at' => now(),
                'created_at' => now(),
            ]
        );
        $outletId = DB::table('outlets')->where('code', 'PP-01')->value('id');

        DB::table('registers')->updateOrInsert(
            ['outlet_id' => $outletId, 'code' => 'REG-01'],
            [
                'name' => 'Register #1',
                'is_active' => true,
                'updated_at' => now(),
                'created_at' => now(),
            ]
        );

        // 2. Seed Users across all 8 RBAC Roles
        $users = [
            [
                'email' => 'superadmin@pos.com',
                'name' => 'Platform Super Admin',
                'role' => 'super_admin',
                'password' => Hash::make('password'),
            ],
            [
                'email' => 'vibolsen2002@gmail.com',
                'name' => 'Vibol',
                'role' => 'super_admin',
                'password' => Hash::make('Vibol@2020'),
            ],
            [
                'email' => 'manager@pos.com',
                'name' => 'Outlet Manager',
                'role' => 'outlet_manager',
                'password' => Hash::make('password'),
            ],
            [
                'email' => 'supervisor@pos.com',
                'name' => 'Store Supervisor',
                'role' => 'supervisor',
                'password' => Hash::make('password'),
            ],
            [
                'email' => 'cashier@pos.com',
                'name' => 'John Cashier',
                'role' => 'cashier',
                'password' => Hash::make('password'),
            ],
            [
                'email' => 'inventory@pos.com',
                'name' => 'Stock Clerk',
                'role' => 'inventory_clerk',
                'password' => Hash::make('password'),
            ],
            [
                'email' => 'accountant@pos.com',
                'name' => 'Finance Accountant',
                'role' => 'accountant',
                'password' => Hash::make('password'),
            ],
            [
                'email' => 'customer@pos.com',
                'name' => 'Demo Customer',
                'role' => 'customer',
                'password' => Hash::make('password'),
            ],
        ];

        $adminUser = null;
        foreach ($users as $userData) {
            $user = User::updateOrCreate(
                ['email' => $userData['email']],
                [
                    'name' => $userData['name'],
                    'role' => $userData['role'],
                    'outlet_id' => $outletId,
                    'password' => $userData['password'],
                ]
            );
            if ($userData['role'] === 'admin') {
                $adminUser = $user;
            }
        }

        // 3. Categories
        $beveragesId = DB::table('categories')->insertGetId([
            'name' => 'Beverages',
            'slug' => 'beverages',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $snacksId = DB::table('categories')->insertGetId([
            'name' => 'Snacks',
            'slug' => 'snacks',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 4. Products
        $p1 = DB::table('products')->insertGetId([
            'category_id' => $beveragesId,
            'name' => 'Iced Americano',
            'sku' => 'BEV-AME-01',
            'description' => 'Cold brew iced coffee',
            'cost_price' => 1.20,
            'selling_price' => 2.50,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $p2 = DB::table('products')->insertGetId([
            'category_id' => $beveragesId,
            'name' => 'Iced Latte',
            'sku' => 'BEV-LAT-01',
            'description' => 'Espresso with fresh milk',
            'cost_price' => 1.50,
            'selling_price' => 3.00,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $p3 = DB::table('products')->insertGetId([
            'category_id' => $snacksId,
            'name' => 'Butter Croissant',
            'sku' => 'SNK-CRO-01',
            'description' => 'Freshly baked croissant',
            'cost_price' => 0.80,
            'selling_price' => 2.00,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 5. Initial Inventory Balances
        foreach ([$p1, $p2, $p3] as $productId) {
            DB::table('inventory_balances')->insert([
                'outlet_id' => $outletId,
                'product_id' => $productId,
                'on_hand' => 100,
                'available' => 100,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('inventory_movements')->insert([
                'outlet_id' => $outletId,
                'product_id' => $productId,
                'quantity_change' => 100,
                'movement_type' => 'receive',
                'created_by' => $adminUser ? $adminUser->id : 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }
}
