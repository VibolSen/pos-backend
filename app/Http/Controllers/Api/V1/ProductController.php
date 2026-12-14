<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\MinioMediaService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ProductController extends Controller
{
    public function index(Request $request)
    {
        $outletId = $request->query('outlet_id', 1);
        $categoryId = $request->query('category_id');
        $search = $request->query('q');

        $query = DB::table('products as p')
            ->leftJoin('categories as c', 'p.category_id', '=', 'c.id')
            ->leftJoin('inventory_balances as ib', function ($join) use ($outletId) {
                $join->on('p.id', '=', 'ib.product_id')
                    ->where('ib.outlet_id', '=', $outletId);
            })
            ->where('p.is_active', true);

        if (!empty($categoryId)) {
            $query->where('p.category_id', $categoryId);
        }

        if (!empty($search)) {
            $query->where(function ($q) use ($search) {
                $q->where('p.name', 'like', "%{$search}%")
                  ->orWhere('p.sku', 'like', "%{$search}%");
            });
        }

        $products = $query->select(
                'p.id',
                'p.name',
                'p.sku',
                'p.description',
                'p.selling_price as price',
                'p.cost_price',
                'p.image_url',
                'p.category_id',
                'c.name as category',
                DB::raw('COALESCE(ib.on_hand, 0) as stock_on_hand')
            )
            ->orderBy('p.id', 'desc')
            ->get();

        if ($products->isNotEmpty() && DB::getSchemaBuilder()->hasTable('product_units')) {
            $productIds = $products->pluck('id')->all();
            $unitsByProduct = DB::table('product_units')
                ->whereIn('product_id', $productIds)
                ->where('is_active', true)
                ->orderBy('conversion_factor')
                ->get()
                ->groupBy('product_id');

            $products = $products->map(function ($p) use ($unitsByProduct) {
                $p->units = $unitsByProduct->get($p->id, collect())->values()->all();
                return $p;
            });
        }

        return response()->json([
            'status' => 'success',
            'data' => $products,
        ]);
    }

    public function show($id)
    {
        $product = DB::table('products as p')
            ->leftJoin('categories as c', 'p.category_id', '=', 'c.id')
            ->where('p.id', $id)
            ->select('p.*', 'c.name as category_name')
            ->first();

        if (!$product) {
            return response()->json(['status' => 'error', 'message' => 'Product not found'], 404);
        }

        $product->balances = DB::table('inventory_balances as ib')
            ->leftJoin('outlets as o', 'ib.outlet_id', '=', 'o.id')
            ->where('ib.product_id', $id)
            ->select('ib.*', 'o.name as outlet_name')
            ->get();

        $product->batches = DB::getSchemaBuilder()->hasTable('product_batches')
            ? DB::table('product_batches as pb')
                ->leftJoin('outlets as o', 'pb.outlet_id', '=', 'o.id')
                ->where('pb.product_id', $id)
                ->select('pb.*', 'o.name as outlet_name')
                ->orderByDesc('pb.id')
                ->limit(20)
                ->get()
            : [];

        $product->units = DB::getSchemaBuilder()->hasTable('product_units')
            ? DB::table('product_units')
                ->where('product_id', $id)
                ->orderBy('conversion_factor')
                ->get()
            : [];

        $product->movements = DB::table('inventory_movements as im')
            ->leftJoin('users as u', 'im.created_by', '=', 'u.id')
            ->leftJoin('outlets as o', 'im.outlet_id', '=', 'o.id')
            ->where('im.product_id', $id)
            ->select('im.*', 'u.name as user_name', 'o.name as outlet_name')
            ->orderByDesc('im.id')
            ->limit(15)
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $product,
        ]);
    }

    public function showByBarcode($code)
    {
        $product = DB::table('products as p')
            ->leftJoin('categories as c', 'p.category_id', '=', 'c.id')
            ->where('p.barcode', $code)
            ->where('p.is_active', true)
            ->select('p.id', 'p.name', 'p.sku', 'p.selling_price as price', 'c.name as category', 'p.barcode')
            ->first();

        if (!$product) {
            $product = DB::table('product_variants as pv')
                ->join('products as p', 'pv.product_id', '=', 'p.id')
                ->leftJoin('categories as c', 'p.category_id', '=', 'c.id')
                ->where('pv.barcode', $code)
                ->where('p.is_active', true)
                ->where('pv.is_active', true)
                ->select(
                    'p.id',
                    'p.name',
                    'pv.sku',
                    DB::raw('COALESCE(pv.selling_price, p.selling_price) as price'),
                    'c.name as category',
                    'pv.barcode',
                    'pv.id as variant_id',
                    'pv.name as variant_name'
                )
                ->first();
        }

        if (!$product && DB::getSchemaBuilder()->hasTable('product_units')) {
            $product = DB::table('product_units as pu')
                ->join('products as p', 'pu.product_id', '=', 'p.id')
                ->leftJoin('categories as c', 'p.category_id', '=', 'c.id')
                ->where('pu.barcode', $code)
                ->where('pu.is_active', true)
                ->where('p.is_active', true)
                ->select(
                    'p.id',
                    'p.name',
                    'p.sku',
                    'pu.selling_price as price',
                    'c.name as category',
                    'pu.barcode',
                    'pu.id as unit_id',
                    'pu.unit_name',
                    'pu.conversion_factor'
                )
                ->first();
        }

        if (!$product) {
            // Fallback: Check if code matches product SKU
            $product = DB::table('products as p')
                ->leftJoin('categories as c', 'p.category_id', '=', 'c.id')
                ->where('p.sku', $code)
                ->where('p.is_active', true)
                ->select('p.id', 'p.name', 'p.sku', 'p.selling_price as price', 'c.name as category', 'p.barcode')
                ->first();
        }

        if (!$product) {
            return response()->json(['status' => 'error', 'message' => 'No product found matching barcode ' . $code], 404);
        }

        return response()->json([
            'status' => 'success',
            'data' => $product,
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'sku' => 'required|string|max:100|unique:products,sku',
            'selling_price' => 'required|numeric|min:0',
            'cost_price' => 'nullable|numeric|min:0',
            'category_id' => 'nullable|integer',
            'description' => 'nullable|string',
            'image_url' => 'nullable|string|max:500',
            'initial_stock' => 'nullable|integer|min:0',
        ]);

        if (!MinioMediaService::isAllowedUrl($validated['image_url'] ?? null)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Product images must be uploaded to MinIO storage.',
            ], 422);
        }

        $productId = DB::table('products')->insertGetId([
            'name' => $validated['name'],
            'sku' => $validated['sku'],
            'selling_price' => $validated['selling_price'],
            'cost_price' => $validated['cost_price'] ?? 0.00,
            'category_id' => $validated['category_id'] ?? null,
            'description' => $validated['description'] ?? null,
            'image_url' => $validated['image_url'] ?? null,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $initialStock = $validated['initial_stock'] ?? 100;
        DB::table('inventory_balances')->insert([
            'outlet_id' => 1,
            'product_id' => $productId,
            'on_hand' => $initialStock,
            'reserved' => 0,
            'available' => $initialStock,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Product created successfully.',
            'data' => ['id' => $productId],
        ], 201);
    }

    public function update(Request $request, $id)
    {
        $validated = $request->validate([
            'name' => 'sometimes|string|max:255',
            'selling_price' => 'sometimes|numeric|min:0',
            'cost_price' => 'sometimes|numeric|min:0',
            'category_id' => 'sometimes|nullable|integer',
            'description' => 'sometimes|nullable|string',
            'image_url' => 'sometimes|nullable|string|max:500',
        ]);

        if (array_key_exists('image_url', $validated) && !MinioMediaService::isAllowedUrl($validated['image_url'])) {
            return response()->json([
                'status' => 'error',
                'message' => 'Product images must be uploaded to MinIO storage.',
            ], 422);
        }

        $existing = DB::table('products')->where('id', $id)->first();
        $validated['updated_at'] = now();
        DB::table('products')->where('id', $id)->update($validated);

        if (
            $existing &&
            array_key_exists('image_url', $validated) &&
            $existing->image_url &&
            $existing->image_url !== $validated['image_url']
        ) {
            MinioMediaService::deleteByUrlOrKey($existing->image_url);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Product updated successfully.',
        ]);
    }

    public function destroy($id)
    {
        DB::table('products')->where('id', $id)->update(['is_active' => false, 'updated_at' => now()]);

        return response()->json([
            'status' => 'success',
            'message' => 'Product deleted successfully.',
        ]);
    }
}
