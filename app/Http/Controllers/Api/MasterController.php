<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Company;
use App\Models\Order;
use App\Models\Supplier;
use App\Models\Unit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class MasterController extends Controller
{
    /**
     * Daftar kolom companies yang aman dipilih sesuai skema DB aktif.
     *
     * @return array<int, string>
     */
    private function companySelectColumns(): array
    {
        $cols = ['id', 'name', 'code', 'is_active'];
        foreach (['address', 'phone', 'logo'] as $extra) {
            if (Schema::hasColumn('companies', $extra)) {
                $cols[] = $extra;
            }
        }
        return $cols;
    }

    /**
     * Ambil daftar company aktif (May Way, Arjuna, dst).
     */
    public function companies(): JsonResponse
    {
        if (! Schema::hasTable('companies')) {
            return response()->json([
                'success' => true,
                'data' => [],
            ]);
        }

        $companies = Company::where('is_active', true)
            ->orderBy('id')
            ->get($this->companySelectColumns());

        return response()->json([
            'success' => true,
            'data' => $companies,
        ]);
    }

    /**
     * Tambah company baru dari pengaturan user.
     */
    public function storeCompany(Request $request): JsonResponse
    {
        if ($request->user()?->role === 'kasir') {
            return response()->json([
                'success' => false,
                'message' => 'Hanya Admin yang dapat mengelola data company.',
            ], 403);
        }

        if (! Schema::hasTable('companies')) {
            return response()->json([
                'success' => false,
                'message' => 'Tabel companies belum tersedia di database. Jalankan DDL/migrasi terlebih dahulu.',
            ], 422);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120', 'unique:companies,name'],
            'code' => ['nullable', 'string', 'max:30', 'unique:companies,code'],
            'address' => ['nullable', 'string', 'max:500'],
            'phone' => ['nullable', 'string', 'max:50'],
            'logo' => ['nullable', 'string', 'max:2000000'],
        ], [
            'name.required' => 'Nama company wajib diisi.',
            'name.unique' => 'Nama company sudah terdaftar.',
        ]);

        $code = ! empty($validated['code'])
            ? strtoupper(trim($validated['code']))
            : strtoupper(Str::slug($validated['name'], ''));

        if (Company::where('code', $code)->exists()) {
            $code .= '_' . strtoupper(Str::random(3));
        }

        $payload = [
            'name' => trim($validated['name']),
            'code' => substr($code, 0, 30),
            'is_active' => true,
        ];
        if (Schema::hasColumn('companies', 'address')) {
            $payload['address'] = isset($validated['address']) && trim($validated['address']) !== ''
                ? trim($validated['address'])
                : null;
        }
        if (Schema::hasColumn('companies', 'phone')) {
            $payload['phone'] = isset($validated['phone']) && trim($validated['phone']) !== ''
                ? trim($validated['phone'])
                : null;
        }
        if (Schema::hasColumn('companies', 'logo')) {
            $payload['logo'] = isset($validated['logo']) && trim($validated['logo']) !== ''
                ? trim($validated['logo'])
                : null;
        }

        $company = Company::create($payload);

        return response()->json([
            'success' => true,
            'message' => 'Company baru berhasil ditambahkan.',
            'data' => $company->fresh(),
        ], 201);
    }

    /**
     * Edit data company (nama, alamat, telepon, dan logo).
     */
    public function updateCompany(Request $request, int $id): JsonResponse
    {
        if ($request->user()?->role === 'kasir') {
            return response()->json([
                'success' => false,
                'message' => 'Hanya Admin yang dapat mengubah data company.',
            ], 403);
        }

        if (! Schema::hasTable('companies')) {
            return response()->json([
                'success' => false,
                'message' => 'Tabel companies belum tersedia di database.',
            ], 422);
        }

        $company = Company::findOrFail($id);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120', 'unique:companies,name,' . $company->id],
            'code' => ['nullable', 'string', 'max:30', 'unique:companies,code,' . $company->id],
            'address' => ['nullable', 'string', 'max:500'],
            'phone' => ['nullable', 'string', 'max:50'],
            'logo' => ['nullable', 'string', 'max:2000000'],
        ], [
            'name.required' => 'Nama company wajib diisi.',
            'name.unique' => 'Nama company sudah terdaftar.',
        ]);

        $payload = [
            'name' => trim($validated['name']),
        ];
        if (! empty($validated['code'])) {
            $payload['code'] = substr(strtoupper(trim($validated['code'])), 0, 30);
        }
        if (Schema::hasColumn('companies', 'address') && array_key_exists('address', $validated)) {
            $payload['address'] = $validated['address'] !== null && trim($validated['address']) !== ''
                ? trim($validated['address'])
                : null;
        }
        if (Schema::hasColumn('companies', 'phone') && array_key_exists('phone', $validated)) {
            $payload['phone'] = $validated['phone'] !== null && trim($validated['phone']) !== ''
                ? trim($validated['phone'])
                : null;
        }
        if (Schema::hasColumn('companies', 'logo') && array_key_exists('logo', $validated)) {
            $payload['logo'] = $validated['logo'] !== null && trim($validated['logo']) !== ''
                ? trim($validated['logo'])
                : null;
        }

        $company->update($payload);

        return response()->json([
            'success' => true,
            'message' => 'Data company berhasil diperbarui.',
            'data' => Company::select($this->companySelectColumns())->find($company->id),
        ]);
    }

    /**
     * Hapus atau nonaktifkan company.
     */
    public function destroyCompany(Request $request, int $id): JsonResponse
    {
        if ($request->user()?->role === 'kasir') {
            return response()->json([
                'success' => false,
                'message' => 'Hanya Admin yang dapat menghapus company.',
            ], 403);
        }

        if (! Schema::hasTable('companies')) {
            return response()->json([
                'success' => false,
                'message' => 'Tabel companies belum tersedia di database.',
            ], 422);
        }

        $company = Company::findOrFail($id);

        $fallbackCompany = Company::where('is_active', true)
            ->where('id', '!=', $company->id)
            ->orderBy('id')
            ->first();

        if (! $fallbackCompany) {
            return response()->json([
                'success' => false,
                'message' => 'Minimal harus ada satu company aktif.',
            ], 422);
        }

        if (Schema::hasColumn('users', 'company_id')) {
            $company->users()->update(['company_id' => $fallbackCompany->id]);
        }

        $hasOrders = Schema::hasColumn('orders', 'company_id')
            && Order::where('company_id', $company->id)->exists();

        if ($hasOrders) {
            $company->update(['is_active' => false]);
        } else {
            $company->delete();
        }

        return response()->json([
            'success' => true,
            'message' => "Company \"{$company->name}\" berhasil dihapus.",
            'data' => [
                'fallback_company' => Company::select($this->companySelectColumns())->find($fallbackCompany->id),
            ],
        ]);
    }

    /**
     * Mengambil daftar master kategori, satuan, dan supplier.
     */
    public function index(Request $request): JsonResponse
    {
        $categoriesQuery = Category::withCount([
            'products' => function ($q) use ($request) {
                $q->where('is_active', true);
                if ($request->filled('company_id') && Schema::hasColumn('products', 'company_id')) {
                    $q->where('company_id', $request->integer('company_id'));
                }
            },
        ]);
        if (Schema::hasColumn('categories', 'parent_id')) {
            $categoriesQuery->with('parent:id,name');
        }

        return response()->json([
            'success' => true,
            'data' => [
                'categories' => $categoriesQuery->get(),
                'units' => Unit::all(),
                'suppliers' => Supplier::all(),
            ],
        ]);
    }

    /**
     * Tambah Supplier / Distributor Baru.
     */
    public function storeSupplier(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'code' => ['nullable', 'string', 'max:30', 'unique:suppliers,code'],
            'contact_person' => ['nullable', 'string', 'max:100'],
            'phone' => ['nullable', 'string', 'max:30'],
            'address' => ['nullable', 'string'],
        ]);

        if (empty($validated['code'])) {
            $validated['code'] = 'SUP-' . strtoupper(Str::random(5));
        }

        $supplier = Supplier::create($validated);

        return response()->json([
            'success' => true,
            'message' => 'Supplier baru berhasil ditambahkan.',
            'data' => $supplier,
        ], 201);
    }

    /**
     * Edit Supplier / Distributor.
     */
    public function updateSupplier(Request $request, int $id): JsonResponse
    {
        $supplier = Supplier::findOrFail($id);
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'code' => ['nullable', 'string', 'max:30', 'unique:suppliers,code,' . $supplier->id],
            'contact_person' => ['nullable', 'string', 'max:100'],
            'phone' => ['nullable', 'string', 'max:30'],
            'address' => ['nullable', 'string'],
        ]);

        if (empty($validated['code'])) {
            $validated['code'] = $supplier->code;
        }

        $supplier->update($validated);

        return response()->json([
            'success' => true,
            'message' => 'Data supplier berhasil diperbarui.',
            'data' => $supplier,
        ]);
    }

    /**
     * Hapus Supplier / Distributor.
     */
    public function destroySupplier(int $id): JsonResponse
    {
        $supplier = Supplier::findOrFail($id);
        $supplier->delete();

        return response()->json([
            'success' => true,
            'message' => 'Supplier berhasil dihapus.',
        ]);
    }

    /**
     * Tambah Kategori Produk Baru.
     */
    public function storeCategory(Request $request): JsonResponse
    {
        $hasParentCol = Schema::hasColumn('categories', 'parent_id');
        $validated = $request->validate([
            'parent_id' => $hasParentCol ? ['nullable', 'exists:categories,id'] : ['nullable'],
            'name' => ['required', 'string', 'max:100'],
            'code' => ['nullable', 'string', 'max:30', 'unique:categories,code'],
            'default_unit' => ['nullable', 'string', 'max:30'],
        ]);

        if (! $hasParentCol) {
            unset($validated['parent_id']);
        }

        if (empty($validated['code'])) {
            $baseCode = strtoupper(Str::slug($validated['name'], '_'));
            $validated['code'] = Category::where('code', $baseCode)->exists()
                ? $baseCode . '_' . strtoupper(Str::random(3))
                : $baseCode;
        }

        $category = Category::create($validated);
        if ($hasParentCol) {
            $category->load('parent:id,name');
        }

        return response()->json([
            'success' => true,
            'message' => 'Kategori baru berhasil ditambahkan.',
            'data' => $category->loadCount(['products' => fn ($q) => $q->where('is_active', true)]),
        ], 201);
    }

    /**
     * Edit Kategori Produk.
     */
    public function updateCategory(Request $request, int $id): JsonResponse
    {
        $category = Category::findOrFail($id);
        $hasParentCol = Schema::hasColumn('categories', 'parent_id');
        $validated = $request->validate([
            'parent_id' => $hasParentCol ? ['nullable', 'exists:categories,id'] : ['nullable'],
            'name' => ['required', 'string', 'max:100'],
            'code' => ['nullable', 'string', 'max:30', 'unique:categories,code,' . $category->id],
            'default_unit' => ['nullable', 'string', 'max:30'],
        ]);

        if (! $hasParentCol) {
            unset($validated['parent_id']);
        } elseif (($validated['parent_id'] ?? null) == $category->id) {
            $validated['parent_id'] = null;
        }

        if (empty($validated['code'])) {
            $validated['code'] = $category->code;
        }

        $category->update($validated);
        if ($hasParentCol) {
            $category->load('parent:id,name');
        }

        return response()->json([
            'success' => true,
            'message' => 'Kategori berhasil diperbarui.',
            'data' => $category->loadCount(['products' => fn ($q) => $q->where('is_active', true)]),
        ]);
    }

    /**
     * Hapus Kategori Produk (jika tidak dipakai produk aktif).
     */
    public function destroyCategory(int $id): JsonResponse
    {
        $category = Category::findOrFail($id);
        $activeProductsCount = $category->products()->where('is_active', true)->count();
        if ($activeProductsCount > 0) {
            return response()->json([
                'success' => false,
                'message' => "Kategori \"{$category->name}\" masih digunakan oleh {$activeProductsCount} produk aktif.",
            ], 422);
        }

        $category->delete();

        return response()->json([
            'success' => true,
            'message' => 'Kategori berhasil dihapus.',
        ]);
    }

    /**
     * Mengambil opsi standar ukuran visus & jenis lensa (sesuai data Excel Optik Arjuna & May Way).
     */
    public function lensVisusOptions(): JsonResponse
    {
        // Standar Spheris: Plano, -0.25 s/d -10.00, +0.25 s/d +10.00 (step 0.25)
        $spheris = ['PLANO'];
        for ($v = 0.25; $v <= 10.00; $v += 0.25) {
            $formatted = sprintf('%.2f', $v);
            $spheris[] = '-' . $formatted;
            $spheris[] = '+' . $formatted;
        }

        // Standar Cylindris: 0.00, -0.25 s/d -6.00, +0.25 s/d +6.00
        $cylindris = ['0.00'];
        for ($v = 0.25; $v <= 6.00; $v += 0.25) {
            $formatted = sprintf('%.2f', $v);
            $cylindris[] = '-' . $formatted;
            $cylindris[] = '+' . $formatted;
        }

        // Standar ADD: +0.75 s/d +3.50
        $adds = ['0.00'];
        for ($v = 0.75; $v <= 3.50; $v += 0.25) {
            $adds[] = '+' . sprintf('%.2f', $v);
        }

        // Jenis Lensa dari Dokumen Excel
        $lensTypes = [
            'Single Vision CRMC / Anti Radiasi',
            'Single Vision Blueray (Blue Cut UV)',
            'Single Vision Photocromic Gray',
            'Single Vision Bluecromic (Blueray + Photocromic)',
            'Kriptok CRMC / Anti Radiasi',
            'Kriptok Blueray',
            'Kriptok Photocromic',
            'Kriptok Bluecromic',
            'Progresif CRMC / Anti Radiasi',
            'Progresif Blueray',
            'Progresif Photocromic',
            'Progresif Bluecromic',
            '(Gosok) CRMC / Anti Radiasi Custom',
            '(Gosok) Blueray Custom',
            '(Gosok) Photocromic Custom',
            '(Gosok) Bluecromic Custom',
        ];

        return response()->json([
            'success' => true,
            'data' => [
                'spheris' => $spheris,
                'cylindris' => $cylindris,
                'adds' => $adds,
                'lens_types' => $lensTypes,
            ],
        ]);
    }
}
