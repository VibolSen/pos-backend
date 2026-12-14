<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\MinioMediaService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class BrandController extends Controller
{
    public function index(Request $request)
    {
        $search = $request->query('q');

        $query = DB::table('brands as b');

        if (!empty($search)) {
            $query->where('b.name', 'like', "%{$search}%");
        }

        $brands = $query->select(
                'b.id',
                'b.name',
                'b.slug',
                'b.logo',
                'b.description',
                'b.is_active',
                'b.created_at',
                DB::raw('(SELECT COUNT(*) FROM products WHERE brand_id = b.id) as products_count')
            )
            ->orderBy('b.name', 'asc')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $brands,
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string|max:500',
            'logo' => 'nullable|string|max:500',
        ]);

        if (!MinioMediaService::isAllowedUrl($validated['logo'] ?? null)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Brand logos must be uploaded to MinIO storage.',
            ], 422);
        }

        $slug = Str::slug($validated['name']) . '-' . rand(100, 999);

        $id = DB::table('brands')->insertGetId([
            'name' => $validated['name'],
            'slug' => $slug,
            'description' => $validated['description'] ?? null,
            'logo' => $validated['logo'] ?? null,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Brand created successfully.',
            'data' => ['id' => $id],
        ], 201);
    }

    public function update(Request $request, $id)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string|max:500',
            'logo' => 'nullable|string|max:500',
        ]);

        if (!MinioMediaService::isAllowedUrl($validated['logo'] ?? null)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Brand logos must be uploaded to MinIO storage.',
            ], 422);
        }

        $existing = DB::table('brands')->where('id', $id)->first();

        $updateData = [
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'updated_at' => now(),
        ];
        if (array_key_exists('logo', $validated)) {
            $updateData['logo'] = $validated['logo'];
        }

        DB::table('brands')->where('id', $id)->update($updateData);

        if (
            $existing &&
            array_key_exists('logo', $validated) &&
            $existing->logo &&
            $existing->logo !== $validated['logo']
        ) {
            MinioMediaService::deleteByUrlOrKey($existing->logo);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Brand updated successfully.',
        ]);
    }

    public function destroy($id)
    {
        $existing = DB::table('brands')->where('id', $id)->first();
        DB::table('brands')->where('id', $id)->delete();

        if ($existing && $existing->logo) {
            MinioMediaService::deleteByUrlOrKey($existing->logo);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Brand deleted successfully.',
        ]);
    }
}
