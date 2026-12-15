<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderPrescription;
use App\Models\Product;
use App\Models\StockMutation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class PosController extends Controller
{
    /**
     * Mengambil daftar riwayat transaksi kasir optik.
     */
    public function orders(Request $request): JsonResponse
    {
        $relations = ['customer', 'cashier', 'items.product.category', 'prescription'];
        if (Schema::hasColumn('orders', 'company_id')) {
            $relations[] = 'company';
        }

        $query = Order::with($relations)
            ->latest('order_date');

        if ($request->filled('company_id') && Schema::hasColumn('orders', 'company_id')) {
            $query->where('company_id', $request->integer('company_id'));
        }

        if ($request->filled('category_id')) {
            $catId = $request->integer('category_id');
            $hasParentCol = Schema::hasColumn('categories', 'parent_id');
            $query->whereHas('items.product', function ($q) use ($catId, $hasParentCol) {
                $q->where('category_id', $catId);
                if ($hasParentCol) {
                    $q->orWhereHas('category', fn ($cq) => $cq->where('parent_id', $catId));
                }
            });
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $hasOrderAddress = Schema::hasColumn('orders', 'customer_address');
            $query->where(function ($q) use ($search, $hasOrderAddress) {
                $q->where('invoice_number', 'like', "%{$search}%")
                    ->orWhere('customer_name', 'like', "%{$search}%")
                    ->orWhere('customer_phone', 'like', "%{$search}%");
                if ($hasOrderAddress) {
                    $q->orWhere('customer_address', 'like', "%{$search}%");
                }
            });
        }

        if ($request->filled('payment_status')) {
            $query->where('payment_status', $request->payment_status);
        }

        if ($request->filled('order_status')) {
            $query->where('order_status', $request->order_status);
        }

        if ($request->filled('date')) {
            $query->whereDate('order_date', $request->date);
        }

        $orders = $query->paginate($request->integer('per_page', 20));

        // Hitung akumulasi total poin per nomor HP agar selalu akurat lintas transaksi
        if (Schema::hasColumn('orders', 'customer_points')) {
            $phonePointsMap = [];
            $allOrderPoints = Order::where('customer_points', '>', 0)
                ->get(['customer_id', 'customer_phone', 'customer_points']);
            foreach ($allOrderPoints as $op) {
                $norm = $this->normalizePhone($op->customer_phone);
                $key = $norm ? 'p:' . $norm : ($op->customer_id ? 'c:' . $op->customer_id : null);
                if ($key) {
                    $phonePointsMap[$key] = ($phonePointsMap[$key] ?? 0) + (int) $op->customer_points;
                }
            }

            $orders->getCollection()->transform(function (Order $order) use ($phonePointsMap) {
                $norm = $this->normalizePhone($order->customer_phone ?? $order->customer?->phone);
                $key = $norm ? 'p:' . $norm : ($order->customer_id ? 'c:' . $order->customer_id : null);
                $accumulated = $key ? ($phonePointsMap[$key] ?? (int) ($order->customer?->points ?? 0)) : (int) ($order->customer_points ?? 0);
                $order->setAttribute('customer_total_points', $accumulated);
                return $order;
            });
        }

        return response()->json([
            'success' => true,
            'data' => $orders,
        ]);
    }

    /**
     * Detail transaksi beserta resep visus dan rincian item.
     */
    public function show(int $id): JsonResponse
    {
        $relations = ['customer', 'cashier', 'items.product.category', 'prescription'];
        if (Schema::hasColumn('orders', 'company_id')) {
            $relations[] = 'company';
        }

        $order = Order::with($relations)
            ->findOrFail($id);

        return response()->json([
            'success' => true,
            'data' => $order,
        ]);
    }

    /**
     * Memproses Checkout Transaksi POS Kasir (Pengurangan Stok & Pembuatan Nota Otomatis).
     */
    public function checkout(Request $request): JsonResponse
    {
        $validated = $request->validate([
            // Customer Info
            'company_id' => ['nullable', 'integer'],
            'customer_id' => ['nullable', 'exists:customers,id'],
            'customer_name' => ['required', 'string', 'max:150'],
            'customer_phone' => ['nullable', 'string', 'max:30'],
            'customer_address' => ['nullable', 'string', 'max:500'],
            'medical_notes' => ['nullable', 'string', 'max:500'],
            'customer_points' => ['nullable', 'integer', 'min:0'],
            'customer_rating' => ['nullable', 'integer', 'min:1', 'max:5'],
            'rating_notes' => ['nullable', 'string', 'max:255'],
            'checked_by' => ['nullable', 'string', 'max:120'],
            'delivery_date' => ['nullable', 'date'],

            // Items
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['nullable', 'exists:products,id'],
            'items.*.item_name' => ['required', 'string', 'max:200'],
            'items.*.qty' => ['required', 'integer', 'min:1'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0'],

            // Financials
            'discount_type' => ['nullable', 'in:percentage,nominal'],
            'discount_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'discount_amount' => ['nullable', 'numeric', 'min:0'],
            'advance_payment' => ['nullable', 'numeric', 'min:0'],
            'payment_method' => ['required', 'string', 'max:30'],
            'notes' => ['nullable', 'string'],

            // Resep Visus (Opsional, jika transaksi kacamata/lensa)
            'has_prescription' => ['nullable', 'boolean'],
            'prescription' => ['nullable', 'array'],
            'prescription.visus_mode' => ['nullable', 'in:administrator,front_liner'],
            'prescription.right_sph' => ['nullable', 'string', 'max:20'],
            'prescription.right_cyl' => ['nullable', 'string', 'max:20'],
            'prescription.right_axis' => ['nullable', 'string', 'max:20'],
            'prescription.right_va' => ['nullable', 'string', 'max:20'],
            'prescription.right_pd' => ['nullable', 'string', 'max:20'],
            'prescription.right_pd_near' => ['nullable', 'string', 'max:20'],
            'prescription.left_sph' => ['nullable', 'string', 'max:20'],
            'prescription.left_cyl' => ['nullable', 'string', 'max:20'],
            'prescription.left_axis' => ['nullable', 'string', 'max:20'],
            'prescription.left_va' => ['nullable', 'string', 'max:20'],
            'prescription.left_pd' => ['nullable', 'string', 'max:20'],
            'prescription.left_pd_near' => ['nullable', 'string', 'max:20'],
            'prescription.add_right' => ['nullable', 'string', 'max:20'],
            'prescription.add_left' => ['nullable', 'string', 'max:20'],
            'prescription.ipd' => ['nullable', 'string', 'max:20'],
            'prescription.frame_details' => ['nullable', 'string', 'max:200'],
            'prescription.lens_details' => ['nullable', 'string', 'max:250'],
            'prescription.notes' => ['nullable', 'string'],
        ]);

        return DB::transaction(function () use ($validated, $request) {
            // 1. Dapatkan atau Buat Pasien / Customer (pencocokan utama via No. HP)
            $customerId = $validated['customer_id'] ?? null;
            $rawPhone = isset($validated['customer_phone']) ? trim($validated['customer_phone']) : null;
            $normalizedPhone = $this->normalizePhone($rawPhone);
            $earnedPoints = max(0, (int) ($validated['customer_points'] ?? 0));

            $customer = $customerId ? Customer::find($customerId) : null;

            if (! $customer && $normalizedPhone) {
                $phoneCandidates = array_values(array_unique(array_filter([
                    $rawPhone,
                    $normalizedPhone,
                    str_starts_with($normalizedPhone, '0') ? '62' . substr($normalizedPhone, 1) : null,
                    str_starts_with($normalizedPhone, '0') ? '+62' . substr($normalizedPhone, 1) : null,
                ])));

                $customer = Customer::whereIn('phone', $phoneCandidates)->first();

                if (! $customer) {
                    $customer = Customer::whereNotNull('phone')
                        ->get(['id', 'phone', 'address', 'medical_notes', 'points'])
                        ->first(fn (Customer $c) => $this->normalizePhone($c->phone) === $normalizedPhone);
                }
            }

            if ($customer) {
                $updates = [];
                if (empty($customer->address) && ! empty($validated['customer_address'])) {
                    $updates['address'] = $validated['customer_address'];
                }
                if (empty($customer->medical_notes) && ! empty($validated['medical_notes'])) {
                    $updates['medical_notes'] = $validated['medical_notes'];
                }
                if (! empty($updates)) {
                    $customer->update($updates);
                }
            } else {
                $customerPayload = [
                    'customer_code' => 'CUST-' . strtoupper(Str::random(6)),
                    'name' => $validated['customer_name'],
                    'phone' => $normalizedPhone ?? $rawPhone,
                    'address' => $validated['customer_address'] ?? null,
                    'medical_notes' => $validated['medical_notes'] ?? null,
                ];
                if (Schema::hasColumn('customers', 'points')) {
                    $customerPayload['points'] = 0;
                }
                $customer = Customer::create($customerPayload);
            }

            if ($earnedPoints > 0 && Schema::hasColumn('customers', 'points')) {
                $customer->increment('points', $earnedPoints);
            }

            $customerId = $customer->id;

            // 2. Hitung Nilai Finansial
            $subtotal = 0;
            foreach ($validated['items'] as $item) {
                $subtotal += ($item['qty'] * $item['unit_price']);
            }

            $discountType = $validated['discount_type'] ?? 'nominal';
            $discountRate = (float) ($validated['discount_rate'] ?? 0);
            $discountAmount = (float) ($validated['discount_amount'] ?? 0);

            if ($discountType === 'percentage') {
                $discountAmount = $discountRate > 0 ? round(($subtotal * $discountRate) / 100, 2) : 0;
            } else {
                $discountRate = 0;
                $discountAmount = min($discountAmount, $subtotal);
            }

            $netTotal = max(0, $subtotal - $discountAmount);
            $advance = (float) ($validated['advance_payment'] ?? 0);
            $balanceDue = max(0, $netTotal - $advance);

            // Tentukan status pembayaran
            $paymentStatus = 'unpaid';
            if ($balanceDue <= 0) {
                $paymentStatus = 'paid';
                $balanceDue = 0;
            } elseif ($advance > 0) {
                $paymentStatus = 'partial_dp';
            }

            // Generate Invoice Number unik berurutan
            $lastOrder = Order::latest('id')->first();
            $nextNumber = $lastOrder ? ($lastOrder->id + 1) : 1;
            $invoiceNumber = '#' . str_pad($nextNumber, 4, '0', STR_PAD_LEFT);

            // Tentukan status pengerjaan (jika ada resep masuk lab, default pending_lab)
            $hasPrescription = ! empty($validated['has_prescription']) || ! empty($validated['prescription']);
            $orderStatus = $hasPrescription ? 'pending_lab' : 'completed';

            // 3. Simpan Header Order
            $orderPayload = [
                'invoice_number' => $invoiceNumber,
                'customer_id' => $customerId,
                'customer_name' => $validated['customer_name'],
                'customer_phone' => $validated['customer_phone'] ?? null,
                'user_id' => $request->user()?->id,
                'order_date' => now(),
                'delivery_date' => ! empty($validated['delivery_date'])
                    ? Carbon::parse($validated['delivery_date'])
                    : now()->addDay(),
                'subtotal' => $subtotal,
                'discount_type' => $discountType,
                'discount_rate' => $discountRate,
                'discount_amount' => $discountAmount,
                'net_total' => $netTotal,
                'advance_payment' => $advance,
                'payment_method' => $validated['payment_method'],
                'balance_due' => $balanceDue,
                'payment_status' => $paymentStatus,
                'order_status' => $orderStatus,
                'notes' => $validated['notes'] ?? null,
            ];
            if (Schema::hasColumn('orders', 'customer_address')) {
                $orderPayload['customer_address'] = $validated['customer_address'] ?? null;
            }
            if (Schema::hasColumn('orders', 'medical_notes')) {
                $orderPayload['medical_notes'] = $validated['medical_notes'] ?? null;
            }
            if (Schema::hasColumn('orders', 'customer_points')) {
                $orderPayload['customer_points'] = $earnedPoints;
            }
            if (Schema::hasColumn('orders', 'customer_rating') && ! empty($validated['customer_rating'])) {
                $orderPayload['customer_rating'] = (int) $validated['customer_rating'];
            }
            if (Schema::hasColumn('orders', 'rating_notes') && ! empty($validated['rating_notes'])) {
                $orderPayload['rating_notes'] = trim($validated['rating_notes']);
            }
            if (Schema::hasColumn('orders', 'checked_by')) {
                $orderPayload['checked_by'] = ! empty($validated['checked_by'])
                    ? trim($validated['checked_by'])
                    : ('Optometri - ' . ($request->user()?->name ?? 'Staff'));
            }
            if (Schema::hasColumn('orders', 'company_id')) {
                $orderPayload['company_id'] = $validated['company_id'] ?? $request->user()?->company_id;
            }
            $order = Order::create($orderPayload);

            // 4. Simpan Order Items & Potong Stok Otomatis (OUT)
            foreach ($validated['items'] as $itemData) {
                $productId = $itemData['product_id'] ?? null;
                $costPrice = 0;

                if ($productId) {
                    $product = Product::lockForUpdate()->find($productId);
                    if ($product) {
                        $costPrice = $product->cost_price;
                        $prevStock = $product->current_stock;
                        $newStock = max(0, $prevStock - $itemData['qty']);

                        $product->update(['current_stock' => $newStock]);

                        // Catat Mutasi Stok Keluar (OUT_SALE)
                        StockMutation::create([
                            'product_id' => $product->id,
                            'mutation_date' => now(),
                            'mutation_type' => 'OUT_SALE',
                            'reference_type' => Order::class,
                            'reference_id' => $order->id,
                            'qty_in' => 0,
                            'qty_out' => $itemData['qty'],
                            'balance_stock' => $newStock,
                            'notes' => "Penjualan POS Invoice {$order->invoice_number} ({$order->customer_name})",
                        ]);
                    }
                }

                OrderItem::create([
                    'order_id' => $order->id,
                    'product_id' => $productId,
                    'item_name' => $itemData['item_name'],
                    'qty' => $itemData['qty'],
                    'cost_price' => $costPrice,
                    'unit_price' => $itemData['unit_price'],
                    'subtotal' => $itemData['qty'] * $itemData['unit_price'],
                ]);
            }

            // 5. Simpan Resep Visus Jika Ada
            if ($hasPrescription && ! empty($validated['prescription'])) {
                $p = $validated['prescription'];
                $prescPayload = [
                    'order_id' => $order->id,
                    'right_sph' => $p['right_sph'] ?? '-',
                    'right_cyl' => $p['right_cyl'] ?? '0.00',
                    'right_axis' => $p['right_axis'] ?? '-',
                    'right_va' => $p['right_va'] ?? '-',
                    'right_pd' => $p['right_pd'] ?? '-',
                    'left_sph' => $p['left_sph'] ?? '-',
                    'left_cyl' => $p['left_cyl'] ?? '0.00',
                    'left_axis' => $p['left_axis'] ?? '-',
                    'left_va' => $p['left_va'] ?? '-',
                    'left_pd' => $p['left_pd'] ?? '-',
                    'add_right' => $p['add_right'] ?? '-',
                    'add_left' => $p['add_left'] ?? '-',
                    'ipd' => $p['ipd'] ?? '-',
                    'frame_details' => $p['frame_details'] ?? null,
                    'lens_details' => $p['lens_details'] ?? null,
                    'notes' => $p['notes'] ?? null,
                ];
                if (Schema::hasColumn('order_prescriptions', 'right_pd_near')) {
                    $prescPayload['right_pd_near'] = $p['right_pd_near'] ?? '-';
                    $prescPayload['left_pd_near'] = $p['left_pd_near'] ?? '-';
                }
                if (Schema::hasColumn('order_prescriptions', 'visus_mode')) {
                    $prescPayload['visus_mode'] = $p['visus_mode'] ?? 'administrator';
                }
                OrderPrescription::create($prescPayload);
            }

            $relations = ['customer', 'cashier', 'items.product', 'prescription'];
            if (Schema::hasColumn('orders', 'company_id')) {
                $relations[] = 'company';
            }

            return response()->json([
                'success' => true,
                'message' => "Transaksi {$order->invoice_number} berhasil diproses.",
                'data' => $order->load($relations),
            ], 201);
        });
    }

    /**
     * Pelunasan sisa tagihan (Balance Due) saat pelanggan mengambil kacamata.
     */
    public function settlePayment(Request $request, int $id): JsonResponse
    {
        $order = Order::findOrFail($id);

        $validated = $request->validate([
            'amount_paid' => ['required', 'numeric', 'min:1'],
            'payment_method' => ['required', 'string', 'max:30'],
        ]);

        $newAdvance = $order->advance_payment + $validated['amount_paid'];
        $newBalance = max(0, $order->net_total - $newAdvance);

        $order->update([
            'advance_payment' => $newAdvance,
            'balance_due' => $newBalance,
            'payment_status' => $newBalance <= 0 ? 'paid' : 'partial_dp',
            'order_status' => $newBalance <= 0 ? 'completed' : $order->order_status,
        ]);

        $relations = ['customer', 'items', 'prescription'];
        if (Schema::hasColumn('orders', 'company_id')) {
            $relations[] = 'company';
        }

        return response()->json([
            'success' => true,
            'message' => 'Pembayaran pelunasan berhasil dicatat.',
            'data' => $order->fresh($relations),
        ]);
    }

    /**
     * Update alur status pengerjaan kacamata (pending_lab -> in_process -> ready_for_pickup -> completed).
     */
    public function updateStatus(Request $request, int $id): JsonResponse
    {
        $order = Order::findOrFail($id);

        $validated = $request->validate([
            'order_status' => ['required', 'in:pending_lab,in_process,ready_for_pickup,completed,cancelled'],
        ]);

        $order->update(['order_status' => $validated['order_status']]);

        return response()->json([
            'success' => true,
            'message' => "Status pesanan diubah menjadi {$validated['order_status']}.",
            'data' => $order,
        ]);
    }

    /**
     * Edit Transaksi POS (koreksi salah input data pelanggan, pembayaran, atau resep visus).
     */
    public function update(Request $request, int $id): JsonResponse
    {
        if ($request->user()?->role === 'kasir') {
            return response()->json([
                'success' => false,
                'message' => 'Akun kasir tidak memiliki akses untuk mengubah transaksi.',
            ], 403);
        }

        $order = Order::with(['prescription', 'customer'])->findOrFail($id);

        $validated = $request->validate([
            'customer_name' => ['required', 'string', 'max:150'],
            'customer_phone' => ['nullable', 'string', 'max:30'],
            'customer_address' => ['nullable', 'string', 'max:500'],
            'medical_notes' => ['nullable', 'string', 'max:500'],
            'customer_points' => ['nullable', 'integer', 'min:0'],
            'customer_rating' => ['nullable', 'integer', 'min:1', 'max:5'],
            'rating_notes' => ['nullable', 'string', 'max:255'],
            'checked_by' => ['nullable', 'string', 'max:120'],
            'delivery_date' => ['nullable', 'date'],
            'discount_type' => ['nullable', 'in:percentage,nominal'],
            'discount_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'discount_amount' => ['nullable', 'numeric', 'min:0'],
            'advance_payment' => ['nullable', 'numeric', 'min:0'],
            'payment_method' => ['nullable', 'string', 'max:30'],
            'order_status' => ['nullable', 'in:pending_lab,in_process,ready_for_pickup,completed,cancelled'],
            'notes' => ['nullable', 'string'],
            'prescription' => ['nullable', 'array'],
            'prescription.visus_mode' => ['nullable', 'in:administrator,front_liner'],
            'prescription.right_sph' => ['nullable', 'string', 'max:20'],
            'prescription.right_cyl' => ['nullable', 'string', 'max:20'],
            'prescription.right_axis' => ['nullable', 'string', 'max:20'],
            'prescription.right_pd' => ['nullable', 'string', 'max:20'],
            'prescription.right_pd_near' => ['nullable', 'string', 'max:20'],
            'prescription.left_sph' => ['nullable', 'string', 'max:20'],
            'prescription.left_cyl' => ['nullable', 'string', 'max:20'],
            'prescription.left_axis' => ['nullable', 'string', 'max:20'],
            'prescription.left_pd' => ['nullable', 'string', 'max:20'],
            'prescription.left_pd_near' => ['nullable', 'string', 'max:20'],
            'prescription.add_right' => ['nullable', 'string', 'max:20'],
            'prescription.add_left' => ['nullable', 'string', 'max:20'],
            'prescription.frame_details' => ['nullable', 'string', 'max:200'],
            'prescription.lens_details' => ['nullable', 'string', 'max:250'],
        ]);

        return DB::transaction(function () use ($order, $validated) {
            $subtotal = (float) $order->subtotal;
            $discountType = $validated['discount_type'] ?? $order->discount_type;
            $discountRate = array_key_exists('discount_rate', $validated)
                ? (float) ($validated['discount_rate'] ?? 0)
                : (float) $order->discount_rate;
            $discountAmount = array_key_exists('discount_amount', $validated)
                ? (float) ($validated['discount_amount'] ?? 0)
                : (float) $order->discount_amount;

            if ($discountType === 'percentage') {
                $discountAmount = $discountRate > 0 ? round(($subtotal * $discountRate) / 100, 2) : 0;
            } else {
                $discountRate = 0;
                $discountAmount = min($discountAmount, $subtotal);
            }

            $netTotal = max(0, $subtotal - $discountAmount);
            $advance = array_key_exists('advance_payment', $validated)
                ? (float) ($validated['advance_payment'] ?? 0)
                : (float) $order->advance_payment;
            $balanceDue = max(0, $netTotal - $advance);

            $paymentStatus = 'unpaid';
            if ($balanceDue <= 0) {
                $paymentStatus = 'paid';
                $balanceDue = 0;
            } elseif ($advance > 0) {
                $paymentStatus = 'partial_dp';
            }

            $orderUpdate = [
                'customer_name' => $validated['customer_name'],
                'customer_phone' => $validated['customer_phone'] ?? null,
                'delivery_date' => ! empty($validated['delivery_date'])
                    ? Carbon::parse($validated['delivery_date'])
                    : $order->delivery_date,
                'discount_type' => $discountType,
                'discount_rate' => $discountRate,
                'discount_amount' => $discountAmount,
                'net_total' => $netTotal,
                'advance_payment' => $advance,
                'payment_method' => $validated['payment_method'] ?? $order->payment_method,
                'balance_due' => $balanceDue,
                'payment_status' => $paymentStatus,
                'order_status' => $validated['order_status'] ?? $order->order_status,
                'notes' => $validated['notes'] ?? $order->notes,
            ];
            if (Schema::hasColumn('orders', 'customer_address')) {
                $orderUpdate['customer_address'] = $validated['customer_address'] ?? null;
            }
            if (Schema::hasColumn('orders', 'medical_notes')) {
                $orderUpdate['medical_notes'] = $validated['medical_notes'] ?? null;
            }
            if (Schema::hasColumn('orders', 'customer_points') && array_key_exists('customer_points', $validated)) {
                $orderUpdate['customer_points'] = (int) ($validated['customer_points'] ?? 0);
            }
            $order->update($orderUpdate);

            if ($order->customer) {
                $custUpdate = [
                    'name' => $validated['customer_name'],
                    'phone' => $validated['customer_phone'] ?? $order->customer->phone,
                    'address' => $validated['customer_address'] ?? $order->customer->address,
                    'medical_notes' => $validated['medical_notes'] ?? $order->customer->medical_notes,
                ];
                if (Schema::hasColumn('customers', 'points') && Schema::hasColumn('orders', 'customer_points')) {
                    $custUpdate['points'] = (int) Order::where('customer_id', $order->customer->id)->sum('customer_points');
                }
                $order->customer->update($custUpdate);
            }

            if (! empty($validated['prescription'])) {
                $p = $validated['prescription'];
                $prescUpdate = [
                    'right_sph' => $p['right_sph'] ?? ($order->prescription->right_sph ?? '-'),
                    'right_cyl' => $p['right_cyl'] ?? ($order->prescription->right_cyl ?? 'PLANO'),
                    'right_axis' => $p['right_axis'] ?? ($order->prescription->right_axis ?? '-'),
                    'right_pd' => $p['right_pd'] ?? ($order->prescription->right_pd ?? '-'),
                    'left_sph' => $p['left_sph'] ?? ($order->prescription->left_sph ?? '-'),
                    'left_cyl' => $p['left_cyl'] ?? ($order->prescription->left_cyl ?? 'PLANO'),
                    'left_axis' => $p['left_axis'] ?? ($order->prescription->left_axis ?? '-'),
                    'left_pd' => $p['left_pd'] ?? ($order->prescription->left_pd ?? '-'),
                    'add_right' => $p['add_right'] ?? ($order->prescription->add_right ?? 'PLANO'),
                    'add_left' => $p['add_left'] ?? ($order->prescription->add_left ?? 'PLANO'),
                    'frame_details' => $p['frame_details'] ?? ($order->prescription->frame_details ?? null),
                    'lens_details' => $p['lens_details'] ?? ($order->prescription->lens_details ?? null),
                ];
                if (Schema::hasColumn('order_prescriptions', 'right_pd_near')) {
                    $prescUpdate['right_pd_near'] = $p['right_pd_near'] ?? ($order->prescription->right_pd_near ?? '-');
                    $prescUpdate['left_pd_near'] = $p['left_pd_near'] ?? ($order->prescription->left_pd_near ?? '-');
                }
                if (Schema::hasColumn('order_prescriptions', 'visus_mode')) {
                    $prescUpdate['visus_mode'] = $p['visus_mode'] ?? ($order->prescription->visus_mode ?? 'administrator');
                }
                if ($order->prescription) {
                    $order->prescription->update($prescUpdate);
                } else {
                    $order->prescription()->create($prescUpdate);
                }
            }

            $relations = ['customer', 'cashier', 'items.product', 'prescription'];
            if (Schema::hasColumn('orders', 'company_id')) {
                $relations[] = 'company';
            }

            return response()->json([
                'success' => true,
                'message' => "Transaksi {$order->invoice_number} berhasil diperbarui.",
                'data' => $order->fresh($relations),
            ]);
        });
    }

    /**
     * Hapus Transaksi POS (otomatis mengembalikan stok produk yang sebelumnya terpotong).
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        if ($request->user()?->role === 'kasir') {
            return response()->json([
                'success' => false,
                'message' => 'Akun kasir tidak memiliki akses untuk menghapus transaksi.',
            ], 403);
        }

        $order = Order::with('items')->findOrFail($id);

        return DB::transaction(function () use ($order) {
            foreach ($order->items as $item) {
                if ($item->product_id) {
                    $product = Product::lockForUpdate()->find($item->product_id);
                    if ($product) {
                        $newStock = $product->current_stock + $item->qty;
                        $product->update(['current_stock' => $newStock]);

                        StockMutation::create([
                            'product_id' => $product->id,
                            'mutation_date' => now(),
                            'mutation_type' => 'IN_ADJUSTMENT',
                            'reference_type' => Order::class,
                            'reference_id' => $order->id,
                            'qty_in' => $item->qty,
                            'qty_out' => 0,
                            'balance_stock' => $newStock,
                            'notes' => "Pengembalian stok (hapus nota {$order->invoice_number})",
                        ]);
                    }
                }
            }

            $invoiceNumber = $order->invoice_number;
            $affectedCustomerId = $order->customer_id;
            $order->delete();

            if ($affectedCustomerId && Schema::hasColumn('customers', 'points') && Schema::hasColumn('orders', 'customer_points')) {
                $recalcPoints = (int) Order::where('customer_id', $affectedCustomerId)->sum('customer_points');
                Customer::where('id', $affectedCustomerId)->update(['points' => $recalcPoints]);
            }

            return response()->json([
                'success' => true,
                'message' => "Transaksi {$invoiceNumber} berhasil dihapus dan stok telah dikembalikan.",
            ]);
        });
    }

    /**
     * Kasir / Admin memberi rating (1-5 bintang) kepada pelanggan pada suatu transaksi.
     */
    public function rateCustomer(Request $request, int $id): JsonResponse
    {
        if (! Schema::hasColumn('orders', 'customer_rating')) {
            return response()->json([
                'success' => false,
                'message' => 'Kolom customer_rating belum tersedia di database. Jalankan DDL terlebih dahulu.',
            ], 422);
        }

        $validated = $request->validate([
            'customer_rating' => ['required', 'integer', 'min:1', 'max:5'],
            'rating_notes' => ['nullable', 'string', 'max:255'],
        ]);

        $order = Order::findOrFail($id);
        $updateData = ['customer_rating' => (int) $validated['customer_rating']];
        if (Schema::hasColumn('orders', 'rating_notes')) {
            $updateData['rating_notes'] = $validated['rating_notes'] ?? null;
        }
        $order->update($updateData);

        return response()->json([
            'success' => true,
            'message' => 'Rating pelanggan berhasil disimpan.',
            'data' => $order->fresh(['customer', 'cashier', 'items.product.category', 'prescription']),
        ]);
    }

    /**
     * Normalisasi nomor HP agar 08..., +628..., dan 628... cocok satu sama lain.
     */
    private function normalizePhone(?string $phone): ?string
    {
        if ($phone === null) {
            return null;
        }
        $digits = preg_replace('/\D+/', '', trim($phone));
        if ($digits === '' || $digits === null) {
            return null;
        }
        if (str_starts_with($digits, '62')) {
            return '0' . substr($digits, 2);
        }
        if (str_starts_with($digits, '8') && strlen($digits) >= 8) {
            return '0' . $digits;
        }

        return $digits;
    }
}
