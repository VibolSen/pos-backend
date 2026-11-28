<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ImportController extends Controller
{
    public function import(Request $request, string $resource)
    {
        $user = $request->user();
        if (
            $user->role === 'inventory_clerk' &&
            !in_array($resource, ['products', 'categories', 'brands'], true)
        ) {
            return response()->json([
                'status' => 'error',
                'message' => "Role [inventory_clerk] cannot import {$resource}.",
            ], 403);
        }

        $validated = $request->validate([
            'rows' => 'required|array|min:1|max:1000',
            'rows.*' => 'required|array',
        ]);

        $rows = $validated['rows'];
        $outletId = (int) ($user->outlet_id ?? 1);

        $result = DB::transaction(function () use ($resource, $rows, $outletId) {
            return match ($resource) {
                'products' => $this->importProducts($rows, $outletId),
                'categories' => $this->importCategories($rows),
                'brands' => $this->importBrands($rows),
                'customers' => $this->importCustomers($rows),
                'suppliers' => $this->importSuppliers($rows),
                'employees' => $this->importEmployees($rows, $outletId),
                default => null,
            };
        });

        if ($result === null) {
            return response()->json([
                'status' => 'error',
                'message' => "Unsupported import resource [{$resource}].",
            ], 404);
        }

        return response()->json([
            'status' => 'success',
            'message' => "Imported {$result['created']} created, {$result['updated']} updated.",
            'data' => $result,
        ]);
    }

    private function importProducts(array $rows, int $outletId): array
    {
        $created = 0;
        $updated = 0;
        $skipped = 0;

        foreach ($rows as $row) {
            $name = trim((string) ($row['name'] ?? ''));
            $sku = trim((string) ($row['sku'] ?? ''));
            if ($name === '' || $sku === '') {
                $skipped++;
                continue;
            }

            $categoryId = null;
            $catName = trim((string) ($row['category_name'] ?? $row['category'] ?? ''));
            if ($catName !== '') {
                $cat = DB::table('categories')->where('name', $catName)->first();
                if ($cat) {
                    $categoryId = $cat->id;
                } else {
                    $categoryId = DB::table('categories')->insertGetId([
                        'name' => $catName,
                        'slug' => Str::slug($catName) . '-' . rand(100, 999),
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }

            $existing = DB::table('products')->where('sku', $sku)->first();
            $sellingPrice = (float) ($row['selling_price'] ?? $row['price'] ?? 0);
            $costPrice = (float) ($row['cost_price'] ?? 0);
            $barcode = trim((string) ($row['barcode'] ?? '')) ?: null;
            $minReorder = (int) ($row['min_reorder_point'] ?? 10);
            $description = trim((string) ($row['description'] ?? '')) ?: null;

            if ($existing) {
                DB::table('products')->where('id', $existing->id)->update([
                    'name' => $name,
                    'barcode' => $barcode ?? $existing->barcode,
                    'selling_price' => $sellingPrice,
                    'cost_price' => $costPrice,
                    'category_id' => $categoryId ?? $existing->category_id,
                    'min_reorder_point' => $minReorder,
                    'description' => $description ?? $existing->description,
                    'is_active' => true,
                    'updated_at' => now(),
                ]);
                $updated++;
            } else {
                $productId = DB::table('products')->insertGetId([
                    'name' => $name,
                    'sku' => $sku,
                    'barcode' => $barcode,
                    'selling_price' => $sellingPrice,
                    'cost_price' => $costPrice,
                    'category_id' => $categoryId,
                    'min_reorder_point' => $minReorder,
                    'description' => $description,
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                $initialStock = (int) ($row['initial_stock'] ?? 0);
                DB::table('inventory_balances')->insert([
                    'outlet_id' => $outletId,
                    'product_id' => $productId,
                    'on_hand' => $initialStock,
                    'reserved' => 0,
                    'available' => $initialStock,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $created++;
            }
        }

        return compact('created', 'updated', 'skipped');
    }

    private function importCategories(array $rows): array
    {
        $created = 0;
        $updated = 0;
        $skipped = 0;

        foreach ($rows as $row) {
            $name = trim((string) ($row['name'] ?? ''));
            if ($name === '') {
                $skipped++;
                continue;
            }

            $existing = DB::table('categories')->where('name', $name)->first();
            if ($existing) {
                $updated++;
            } else {
                DB::table('categories')->insert([
                    'name' => $name,
                    'slug' => Str::slug($name) . '-' . rand(100, 999),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $created++;
            }
        }

        return compact('created', 'updated', 'skipped');
    }

    private function importBrands(array $rows): array
    {
        $created = 0;
        $updated = 0;
        $skipped = 0;

        foreach ($rows as $row) {
            $name = trim((string) ($row['name'] ?? ''));
            if ($name === '') {
                $skipped++;
                continue;
            }

            $desc = trim((string) ($row['description'] ?? '')) ?: null;
            $existing = DB::table('brands')->where('name', $name)->first();
            if ($existing) {
                DB::table('brands')->where('id', $existing->id)->update([
                    'description' => $desc ?? $existing->description,
                    'updated_at' => now(),
                ]);
                $updated++;
            } else {
                DB::table('brands')->insert([
                    'name' => $name,
                    'slug' => Str::slug($name) . '-' . rand(100, 999),
                    'description' => $desc,
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $created++;
            }
        }

        return compact('created', 'updated', 'skipped');
    }

    private function importCustomers(array $rows): array
    {
        $created = 0;
        $updated = 0;
        $skipped = 0;

        foreach ($rows as $row) {
            $name = trim((string) ($row['name'] ?? ''));
            if ($name === '') {
                $skipped++;
                continue;
            }

            $email = trim((string) ($row['email'] ?? '')) ?: null;
            $phone = trim((string) ($row['phone'] ?? '')) ?: null;
            $address = trim((string) ($row['address'] ?? '')) ?: null;
            $points = (int) ($row['loyalty_points'] ?? 0);

            $existing = $email
                ? DB::table('customers')->where('email', $email)->first()
                : null;

            if ($existing) {
                DB::table('customers')->where('id', $existing->id)->update([
                    'name' => $name,
                    'phone' => $phone ?? $existing->phone,
                    'address' => $address ?? $existing->address,
                    'loyalty_points' => $points,
                    'updated_at' => now(),
                ]);
                $updated++;
            } else {
                DB::table('customers')->insert([
                    'name' => $name,
                    'code' => 'CUST-' . strtoupper(substr(uniqid(), -6)),
                    'email' => $email,
                    'phone' => $phone,
                    'address' => $address,
                    'loyalty_points' => $points,
                    'total_spent' => 0,
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $created++;
            }
        }

        return compact('created', 'updated', 'skipped');
    }

    private function importSuppliers(array $rows): array
    {
        $created = 0;
        $updated = 0;
        $skipped = 0;

        foreach ($rows as $row) {
            $name = trim((string) ($row['name'] ?? ''));
            if ($name === '') {
                $skipped++;
                continue;
            }

            $contact = trim((string) ($row['contact_name'] ?? '')) ?: null;
            $email = trim((string) ($row['email'] ?? '')) ?: null;
            $phone = trim((string) ($row['phone'] ?? '')) ?: null;
            $address = trim((string) ($row['address'] ?? '')) ?: null;

            $existing = DB::table('suppliers')->where('name', $name)->first();
            if ($existing) {
                DB::table('suppliers')->where('id', $existing->id)->update([
                    'contact_name' => $contact ?? $existing->contact_name,
                    'email' => $email ?? $existing->email,
                    'phone' => $phone ?? $existing->phone,
                    'address' => $address ?? $existing->address,
                    'updated_at' => now(),
                ]);
                $updated++;
            } else {
                DB::table('suppliers')->insert([
                    'name' => $name,
                    'code' => 'SUP-' . strtoupper(substr(uniqid(), -6)),
                    'contact_name' => $contact,
                    'email' => $email,
                    'phone' => $phone,
                    'address' => $address,
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $created++;
            }
        }

        return compact('created', 'updated', 'skipped');
    }

    private function importEmployees(array $rows, int $outletId): array
    {
        $created = 0;
        $updated = 0;
        $skipped = 0;

        foreach ($rows as $row) {
            $firstName = trim((string) ($row['first_name'] ?? ''));
            $lastName = trim((string) ($row['last_name'] ?? ''));
            if ($firstName === '' || $lastName === '') {
                $skipped++;
                continue;
            }

            DB::table('employees')->insert([
                'employee_code' => 'EMP-' . rand(100, 999) . '-' . strtoupper(substr(uniqid(), -2)),
                'first_name' => $firstName,
                'last_name' => $lastName,
                'email' => trim((string) ($row['email'] ?? '')) ?: null,
                'phone' => trim((string) ($row['phone'] ?? '')) ?: null,
                'outlet_id' => $outletId,
                'designation' => trim((string) ($row['designation'] ?? 'Staff')) ?: 'Staff',
                'employment_type' => trim((string) ($row['employment_type'] ?? 'Full-time')) ?: 'Full-time',
                'hire_date' => now()->toDateString(),
                'salary' => (float) ($row['salary'] ?? 0),
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $created++;
        }

        return compact('created', 'updated', 'skipped');
    }
}
