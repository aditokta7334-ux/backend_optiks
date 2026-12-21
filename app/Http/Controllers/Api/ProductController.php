<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\StockMutation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class ProductController extends Controller
{
    /**
     * Daftar produk optik dengan pencarian, filter kategori, dan pagination.
     */
    public function index(Request $request): JsonResponse
    {
        $relations = Schema::hasColumn('categories', 'parent_id')
            ? ['category.parent', 'unit']
            : ['category', 'unit'];
        if (Schema::hasColumn('products', 'company_id')) {
            $relations[] = 'company';
        }
        $query = Product::with($relations)->where('is_active', true);

        if ($request->filled('company_id') && Schema::hasColumn('products', 'company_id')) {
            $query->where('company_id', $request->integer('company_id'));
        }

        if ($request->filled('category_id')) {
            $query->where('category_id', $request->category_id);
        }

        if ($request->filled('item_type')) {
            $query->where('item_type', $request->item_type);
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('sku', 'like', "%{$search}%")
                    ->orWhere('barcode', 'like', "%{$search}%")
                    ->orWhere('brand', 'like', "%{$search}%");
            });
        }

        if ($request->boolean('low_stock_only')) {
            $query->whereColumn('current_stock', '<=', 'min_stock_alert');
        }

        $products = $query->orderBy('name')->get();

        return response()->json([
            'success' => true,
            'data' => $products,
        ]);
    }

    /**
     * Tambah produk baru ke master data inventori.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'category_id' => ['required', 'exists:categories,id'],
            'unit_id' => ['nullable', 'exists:units,id'],
            'company_id' => ['nullable', 'integer'],
            'sku' => ['nullable', 'string', 'max:50', 'unique:products,sku'],
            'barcode' => ['nullable', 'string', 'max:60'],
            'name' => ['required', 'string', 'max:200'],
            'brand' => ['nullable', 'string', 'max:100'],
            'cost_price' => ['required', 'numeric', 'min:0'],
            'selling_price' => ['required', 'numeric', 'min:0'],
            'current_stock' => ['nullable', 'integer', 'min:0'],
            'min_stock_alert' => ['nullable', 'integer', 'min:0'],
            'item_type' => ['nullable', 'string', 'max:30'],
            'lens_sph' => ['nullable', 'string', 'max:20'],
            'lens_cyl' => ['nullable', 'string', 'max:20'],
            'lens_add' => ['nullable', 'string', 'max:20'],
            'description' => ['nullable', 'string'],
        ]);

        $hasLensCols = Schema::hasColumn('products', 'lens_sph');
        if (! $hasLensCols) {
            unset($validated['lens_sph'], $validated['lens_cyl'], $validated['lens_add']);
        }

        $hasCompanyCol = Schema::hasColumn('products', 'company_id');
        if ($hasCompanyCol) {
            $validated['company_id'] = $validated['company_id'] ?? $request->user()?->company_id;
        } else {
            unset($validated['company_id']);
        }

        $initialStock = (int) ($validated['current_stock'] ?? 0);
        $trimmedName = trim($validated['name']);
        $validated['name'] = $trimmedName;

        // Jika nama + kategori (+ company) sudah ada pada produk aktif, otomatis tambah qty stoknya
        $existingQuery = Product::where('is_active', true)
            ->where('category_id', $validated['category_id'])
            ->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($trimmedName)]);
        if ($hasCompanyCol && ! empty($validated['company_id'])) {
            $existingQuery->where('company_id', $validated['company_id']);
        }
        $existing = $existingQuery->first();

        if ($existing) {
            return DB::transaction(function () use ($existing, $validated, $initialStock, $hasLensCols) {
                $product = Product::lockForUpdate()->findOrFail($existing->id);
                $newStock = $product->current_stock + $initialStock;

                $updateData = [
                    'current_stock' => $newStock,
                    'cost_price' => $validated['cost_price'],
                    'selling_price' => $validated['selling_price'],
                ];
                if ($hasLensCols && ($validated['item_type'] ?? $product->item_type) === 'lens') {
                    if (array_key_exists('lens_sph', $validated)) {
                        $updateData['lens_sph'] = $validated['lens_sph'];
                    }
                    if (array_key_exists('lens_cyl', $validated)) {
                        $updateData['lens_cyl'] = $validated['lens_cyl'];
                    }
                    if (array_key_exists('lens_add', $validated)) {
                        $updateData['lens_add'] = $validated['lens_add'];
                    }
                }
                $product->update($updateData);

                if ($initialStock > 0) {
                    StockMutation::create([
                        'product_id' => $product->id,
                        'mutation_date' => now(),
                        'mutation_type' => 'IN_PURCHASE',
                        'qty_in' => $initialStock,
                        'qty_out' => 0,
                        'balance_stock' => $newStock,
                        'notes' => 'Penambahan stok otomatis (nama & kategori produk sudah ada)',
                    ]);
                }

                return response()->json([
                    'success' => true,
                    'updated_existing' => true,
                    'message' => "Produk \"{$product->name}\" sudah ada. Stok ditambah +{$initialStock} (Total: {$newStock}).",
                    'data' => $product->load(['category', 'unit']),
                ]);
            });
        }

        if (empty($validated['sku'])) {
            $validated['sku'] = 'PRD-' . strtoupper(Str::random(8));
        }

        $product = Product::create($validated);

        if ($initialStock > 0) {
            StockMutation::create([
                'product_id' => $product->id,
                'mutation_date' => now(),
                'mutation_type' => 'IN_PURCHASE',
                'qty_in' => $initialStock,
                'qty_out' => 0,
                'balance_stock' => $initialStock,
                'notes' => 'Input stok awal produk baru',
            ]);
        }

        return response()->json([
            'success' => true,
            'updated_existing' => false,
            'message' => 'Produk berhasil ditambahkan.',
            'data' => $product->load(['category', 'unit']),
        ], 201);
    }

    /**
     * Detail produk.
     */
    public function show(int $id): JsonResponse
    {
        $product = Product::with(['category', 'unit', 'stockMutations' => function ($q) {
            $q->latest('mutation_date')->take(20);
        }])->findOrFail($id);

        return response()->json([
            'success' => true,
            'data' => $product,
        ]);
    }

    /**
     * Update data produk.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $product = Product::findOrFail($id);

        $validated = $request->validate([
            'category_id' => ['required', 'exists:categories,id'],
            'unit_id' => ['nullable', 'exists:units,id'],
            'company_id' => ['nullable', 'integer'],
            'sku' => ['nullable', 'string', 'max:50', 'unique:products,sku,' . $product->id],
            'barcode' => ['nullable', 'string', 'max:60'],
            'name' => ['required', 'string', 'max:200'],
            'brand' => ['nullable', 'string', 'max:100'],
            'cost_price' => ['required', 'numeric', 'min:0'],
            'selling_price' => ['required', 'numeric', 'min:0'],
            'current_stock' => ['nullable', 'integer', 'min:0'],
            'min_stock_alert' => ['nullable', 'integer', 'min:0'],
            'item_type' => ['nullable', 'string', 'max:30'],
            'lens_sph' => ['nullable', 'string', 'max:20'],
            'lens_cyl' => ['nullable', 'string', 'max:20'],
            'lens_add' => ['nullable', 'string', 'max:20'],
            'description' => ['nullable', 'string'],
        ]);

        if (empty($validated['sku'])) {
            $validated['sku'] = $product->sku;
        }
        if (! Schema::hasColumn('products', 'lens_sph')) {
            unset($validated['lens_sph'], $validated['lens_cyl'], $validated['lens_add']);
        }
        $hasCompanyCol = Schema::hasColumn('products', 'company_id');
        if (! $hasCompanyCol || ! array_key_exists('company_id', $validated) || $validated['company_id'] === null) {
            unset($validated['company_id']);
        }

        $oldStock = $product->current_stock;
        $product->update($validated);

        if (array_key_exists('current_stock', $validated) && $validated['current_stock'] !== null) {
            $newStock = (int) $validated['current_stock'];
            $diff = $newStock - $oldStock;
            if ($diff !== 0) {
                StockMutation::create([
                    'product_id' => $product->id,
                    'mutation_date' => now(),
                    'mutation_type' => $diff > 0 ? 'IN_ADJUSTMENT' : 'OUT_ADJUSTMENT',
                    'qty_in' => $diff > 0 ? $diff : 0,
                    'qty_out' => $diff < 0 ? abs($diff) : 0,
                    'balance_stock' => $newStock,
                    'notes' => 'Penyesuaian stok via Edit Master Produk',
                ]);
            }
        }

        $relations = ['category', 'unit'];
        if ($hasCompanyCol) {
            $relations[] = 'company';
        }

        return response()->json([
            'success' => true,
            'message' => 'Data produk berhasil diperbarui.',
            'data' => $product->load($relations),
        ]);
    }

    /**
     * Nonaktifkan produk.
     */
    public function destroy(int $id): JsonResponse
    {
        $product = Product::findOrFail($id);
        $product->update(['is_active' => false]);

        return response()->json([
            'success' => true,
            'message' => 'Produk berhasil dinonaktifkan.',
        ]);
    }
}
