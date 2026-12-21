<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

class DashboardController extends Controller
{
    /**
     * Ringkasan KPI Dashboard Optik (Harian / Bulanan / Tahunan).
     */
    public function stats(Request $request): JsonResponse
    {
        [$period, $refDate, $start, $end, $periodLabel] = $this->resolvePeriodRange($request);

        $hasCompanyColumn = Schema::hasColumn('orders', 'company_id');
        $companyId = $request->filled('company_id') && is_numeric($request->input('company_id'))
            ? (int) $request->input('company_id')
            : null;
        $selectedCompany = ($companyId && Schema::hasTable('companies'))
            ? Company::find($companyId)
            : null;
        $activeCompanyId = ($hasCompanyColumn && $companyId) ? $companyId : null;

        $orderQuery = function () use ($activeCompanyId) {
            $q = Order::query()->where('order_status', '!=', 'cancelled');
            if ($activeCompanyId !== null) {
                $q->where('company_id', $activeCompanyId);
            }
            return $q;
        };

        // Hitung data untuk Harian, Bulanan, dan Tahunan terhadap tanggal acuan
        $dayOrders = $orderQuery()->whereDate('order_date', $refDate)->get();
        $todaySales = (float) $dayOrders->sum('net_total');
        $todayOrdersCount = $dayOrders->count();

        $monthOrders = $orderQuery()->whereYear('order_date', $refDate->year)
            ->whereMonth('order_date', $refDate->month)
            ->get();
        $monthSales = (float) $monthOrders->sum('net_total');
        $monthOrdersCount = $monthOrders->count();

        $yearOrders = $orderQuery()->whereYear('order_date', $refDate->year)->get();
        $yearSales = (float) $yearOrders->sum('net_total');
        $yearOrdersCount = $yearOrders->count();

        // Tentukan rentang periode aktif & grafik berdasarkan filter
        $chartSales = [];

        if ($period === 'range') {
            $periodOrders = $orderQuery()->whereBetween('order_date', [$start, $end])->get();
            $diffDays = (int) $start->copy()->startOfDay()->diffInDays($end->copy()->startOfDay()) + 1;
            $chartTitle = 'Tren Penjualan ' . $periodLabel;

            if ($diffDays <= 31) {
                $chartSubtitle = "Grafik {$diffDays} Hari";
                for ($i = 0; $i < $diffDays; $i++) {
                    $d = $start->copy()->startOfDay()->addDays($i);
                    $dTotal = $orderQuery()->whereDate('order_date', $d)->sum('net_total');
                    $dCount = $orderQuery()->whereDate('order_date', $d)->count();
                    $chartSales[] = [
                        'date' => $d->format('Y-m-d'),
                        'day_name' => $d->format('d/m'),
                        'total' => (float) $dTotal,
                        'count' => $dCount,
                    ];
                }
            } else {
                $chartSubtitle = 'Grafik Bulanan';
                $cursor = $start->copy()->startOfMonth();
                $endMonth = $end->copy()->startOfMonth();
                while ($cursor->lte($endMonth)) {
                    $mStart = $cursor->copy()->startOfMonth();
                    $mEnd = $cursor->copy()->endOfMonth();
                    if ($mStart->lt($start)) $mStart = $start->copy();
                    if ($mEnd->gt($end)) $mEnd = $end->copy();
                    $mTotal = $orderQuery()->whereBetween('order_date', [$mStart, $mEnd])->sum('net_total');
                    $mCount = $orderQuery()->whereBetween('order_date', [$mStart, $mEnd])->count();
                    $chartSales[] = [
                        'date' => $cursor->format('Y-m-d'),
                        'day_name' => $cursor->translatedFormat('M y'),
                        'total' => (float) $mTotal,
                        'count' => $mCount,
                    ];
                    $cursor->addMonth();
                }
            }
        } elseif ($period === 'yearly') {
            $periodOrders = $yearOrders;
            $chartTitle = 'Tren Penjualan Tahun ' . $refDate->format('Y');
            $chartSubtitle = 'Grafik 12 Bulan';

            for ($m = 1; $m <= 12; $m++) {
                $monthDate = Carbon::create($refDate->year, $m, 1);
                $mTotal = $orderQuery()->whereYear('order_date', $refDate->year)
                    ->whereMonth('order_date', $m)
                    ->sum('net_total');
                $mCount = $orderQuery()->whereYear('order_date', $refDate->year)
                    ->whereMonth('order_date', $m)
                    ->count();
                $chartSales[] = [
                    'date' => $monthDate->format('Y-m-d'),
                    'day_name' => $monthDate->translatedFormat('M'),
                    'total' => (float) $mTotal,
                    'count' => $mCount,
                ];
            }
        } elseif ($period === 'monthly') {
            $periodOrders = $monthOrders;
            $chartTitle = 'Tren Penjualan 6 Bulan Terakhir';
            $chartSubtitle = 'Grafik Bulanan';

            for ($i = 5; $i >= 0; $i--) {
                $monthDate = $refDate->copy()->startOfMonth()->subMonths($i);
                $mTotal = $orderQuery()->whereYear('order_date', $monthDate->year)
                    ->whereMonth('order_date', $monthDate->month)
                    ->sum('net_total');
                $mCount = $orderQuery()->whereYear('order_date', $monthDate->year)
                    ->whereMonth('order_date', $monthDate->month)
                    ->count();
                $chartSales[] = [
                    'date' => $monthDate->format('Y-m-d'),
                    'day_name' => $monthDate->translatedFormat('M'),
                    'total' => (float) $mTotal,
                    'count' => $mCount,
                ];
            }
        } else {
            $periodOrders = $dayOrders;
            $chartTitle = 'Tren Penjualan 7 Hari Terakhir';
            $chartSubtitle = 'Grafik Harian';

            for ($i = 6; $i >= 0; $i--) {
                $date = $refDate->copy()->subDays($i);
                $dayTotal = $orderQuery()->whereDate('order_date', $date)->sum('net_total');
                $dayCount = $orderQuery()->whereDate('order_date', $date)->count();
                $chartSales[] = [
                    'date' => $date->format('Y-m-d'),
                    'day_name' => $date->translatedFormat('D'),
                    'total' => (float) $dayTotal,
                    'count' => $dayCount,
                ];
            }
        }

        $periodSales = (float) $periodOrders->sum('net_total');
        $periodOrdersCount = $periodOrders->count();
        $periodBalanceDue = (float) $periodOrders
            ->where('payment_status', '!=', 'paid')
            ->where('balance_due', '>', 0)
            ->sum('balance_due');

        // Total seluruh piutang pelanggan aktif (semua periode)
        $totalBalanceDue = (float) $orderQuery()->where('payment_status', '!=', 'paid')
            ->where('balance_due', '>', 0)
            ->sum('balance_due');

        // Pipeline Status Order Kacamata pada periode terpilih
        $pendingLabCount = $orderQuery()->whereBetween('order_date', [$start, $end])
            ->whereIn('order_status', ['pending_lab', 'in_process'])
            ->count();
        $readyForPickupCount = $orderQuery()->whereBetween('order_date', [$start, $end])
            ->where('order_status', 'ready_for_pickup')
            ->count();

        $pipeline = [
            'pending_lab' => $orderQuery()->whereBetween('order_date', [$start, $end])
                ->where('order_status', 'pending_lab')
                ->count(),
            'in_process' => $orderQuery()->whereBetween('order_date', [$start, $end])
                ->where('order_status', 'in_process')
                ->count(),
            'ready_for_pickup' => $readyForPickupCount,
            'completed' => $orderQuery()->whereBetween('order_date', [$start, $end])
                ->where('order_status', 'completed')
                ->count(),
        ];

        // Produk dengan Stok Kritis (Stok <= Batas Minimal)
        $lowStockQuery = Product::whereColumn('current_stock', '<=', 'min_stock_alert')
            ->where('is_active', true);
        if ($activeCompanyId !== null && Schema::hasColumn('products', 'company_id')) {
            $lowStockQuery->where('company_id', $activeCompanyId);
        }
        $lowStockProducts = (clone $lowStockQuery)
            ->with('category')
            ->take(8)
            ->get();
        $lowStockCount = (clone $lowStockQuery)->count();

        $companies = Schema::hasTable('companies')
            ? Company::where('is_active', true)->orderBy('id')->get(['id', 'name', 'code'])
            : collect();

        // Akumulasi otomatis poin pelanggan berdasarkan No. HP dari seluruh transaksi (terfilter company jika dipilih)
        $topPointCustomers = collect();
        $hasOrderPoints = Schema::hasColumn('orders', 'customer_points');
        $hasOrderRating = Schema::hasColumn('orders', 'customer_rating');

        if ($hasOrderPoints) {
            $selectCols = ['id', 'customer_id', 'customer_name', 'customer_phone', 'customer_points'];
            if ($hasOrderRating) {
                $selectCols[] = 'customer_rating';
            }

            $grouped = [];
            $ordersForPoints = $orderQuery()->get($selectCols);
            foreach ($ordersForPoints as $ord) {
                $pts = (int) ($ord->customer_points ?? 0);
                $rating = $hasOrderRating && $ord->customer_rating ? (int) $ord->customer_rating : null;
                if ($pts <= 0 && $rating === null) {
                    continue;
                }
                $normPhone = $this->normalizePhone($ord->customer_phone);
                $key = $normPhone ? 'p:' . $normPhone : ($ord->customer_id ? 'c:' . $ord->customer_id : 'o:' . $ord->id);
                if (! isset($grouped[$key])) {
                    $grouped[$key] = [
                        'id' => (int) ($ord->customer_id ?? $ord->id),
                        'customer_code' => $ord->customer_id ? 'CUST-' . str_pad((string) $ord->customer_id, 4, '0', STR_PAD_LEFT) : null,
                        'name' => $ord->customer_name,
                        'phone' => $normPhone ?? $ord->customer_phone,
                        'points' => 0,
                        'orders_count' => 0,
                        'rating_sum' => 0,
                        'rating_count' => 0,
                    ];
                }
                $grouped[$key]['points'] += $pts;
                $grouped[$key]['orders_count'] += 1;
                if ($rating !== null) {
                    $grouped[$key]['rating_sum'] += $rating;
                    $grouped[$key]['rating_count'] += 1;
                }
            }

            $topPointCustomers = collect(array_values($grouped))
                ->filter(fn (array $row) => $row['points'] > 0)
                ->map(function (array $row) {
                    $row['avg_rating'] = $row['rating_count'] > 0
                        ? round($row['rating_sum'] / $row['rating_count'], 1)
                        : null;
                    unset($row['rating_sum'], $row['rating_count']);
                    return $row;
                })
                ->sortByDesc('points')
                ->take(15)
                ->values();
        }

        if ($topPointCustomers->isEmpty() && $activeCompanyId === null && Schema::hasColumn('customers', 'points')) {
            $topPointCustomers = Customer::where('points', '>', 0)
                ->orderByDesc('points')
                ->orderByDesc('updated_at')
                ->take(15)
                ->get(['id', 'customer_code', 'name', 'phone', 'points']);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'company_id' => $selectedCompany?->id,
                'company_name' => $selectedCompany?->name,
                'companies' => $companies,
                'top_point_customers' => $topPointCustomers,
                'period' => $period,
                'period_label' => $periodLabel,
                'reference_date' => $refDate->format('Y-m-d'),
                'start_date' => $start->format('Y-m-d'),
                'end_date' => $end->format('Y-m-d'),
                'period_sales' => $periodSales,
                'period_orders_count' => $periodOrdersCount,
                'period_balance_due' => $periodBalanceDue,
                'today_sales' => $todaySales,
                'today_orders_count' => $todayOrdersCount,
                'month_sales' => $monthSales,
                'month_orders_count' => $monthOrdersCount,
                'year_sales' => $yearSales,
                'year_orders_count' => $yearOrdersCount,
                'total_balance_due' => $totalBalanceDue,
                'pending_lab_count' => $pendingLabCount,
                'ready_for_pickup_count' => $readyForPickupCount,
                'low_stock_count' => $lowStockCount,
                'low_stock_products' => $lowStockProducts,
                'chart_title' => $chartTitle,
                'chart_subtitle' => $chartSubtitle,
                'chart_sales' => $chartSales,
                'pipeline' => $pipeline,
            ],
        ]);
    }

    /**
     * Data lengkap laporan penjualan untuk export Excel & PDF (Harian / Bulanan / Tahunan / Range Tanggal).
     */
    public function report(Request $request): JsonResponse
    {
        [$period, $refDate, $start, $end, $periodLabel] = $this->resolvePeriodRange($request);

        $hasCompanyColumn = Schema::hasColumn('orders', 'company_id');
        $companyId = $request->filled('company_id') && is_numeric($request->input('company_id'))
            ? (int) $request->input('company_id')
            : null;
        $selectedCompany = ($companyId && Schema::hasTable('companies'))
            ? Company::find($companyId)
            : null;

        $relations = ['customer', 'cashier', 'items.product.category', 'prescription'];
        if ($hasCompanyColumn) {
            $relations[] = 'company';
        }

        $query = Order::with($relations)
            ->where('order_status', '!=', 'cancelled')
            ->whereBetween('order_date', [$start, $end])
            ->orderBy('order_date');

        if ($hasCompanyColumn && $companyId) {
            $query->where('company_id', $companyId);
        }

        $orders = $query->get();

        return response()->json([
            'success' => true,
            'data' => [
                'period' => $period,
                'period_label' => $periodLabel,
                'start_date' => $start->format('Y-m-d'),
                'end_date' => $end->format('Y-m-d'),
                'company_id' => $selectedCompany?->id,
                'company_name' => $selectedCompany?->name ?? 'Semua Company',
                'summary' => [
                    'total_orders' => $orders->count(),
                    'total_subtotal' => (float) $orders->sum('subtotal'),
                    'total_discount' => (float) $orders->sum('discount_amount'),
                    'total_sales' => (float) $orders->sum('net_total'),
                    'total_paid' => (float) $orders->sum('advance_payment'),
                    'total_balance_due' => (float) $orders->where('payment_status', '!=', 'paid')->sum('balance_due'),
                    'total_points' => Schema::hasColumn('orders', 'customer_points')
                        ? (int) $orders->sum('customer_points')
                        : 0,
                ],
                'orders' => $orders,
            ],
        ]);
    }

    /**
     * @return array{0: string, 1: Carbon, 2: Carbon, 3: Carbon, 4: string}
     */
    private function resolvePeriodRange(Request $request): array
    {
        $period = $request->input('period', 'daily');
        if (! in_array($period, ['daily', 'monthly', 'yearly', 'range'], true)) {
            $period = 'daily';
        }

        try {
            $refDate = $request->filled('date')
                ? Carbon::parse($request->input('date'))
                : Carbon::today();
        } catch (\Throwable) {
            $refDate = Carbon::today();
        }

        if ($period === 'range') {
            try {
                $start = $request->filled('start_date')
                    ? Carbon::parse($request->input('start_date'))->startOfDay()
                    : $refDate->copy()->startOfDay();
                $end = $request->filled('end_date')
                    ? Carbon::parse($request->input('end_date'))->endOfDay()
                    : $start->copy()->endOfDay();
            } catch (\Throwable) {
                $start = $refDate->copy()->startOfDay();
                $end = $refDate->copy()->endOfDay();
            }
            if ($end->lt($start)) {
                [$start, $end] = [$end->copy()->startOfDay(), $start->copy()->endOfDay()];
            }
            $periodLabel = $start->format('d M Y') . ' - ' . $end->format('d M Y');

            return [$period, $refDate, $start, $end, $periodLabel];
        }

        if ($period === 'yearly') {
            $start = $refDate->copy()->startOfYear();
            $end = $refDate->copy()->endOfYear();
            $periodLabel = $refDate->format('Y');

            return [$period, $refDate, $start, $end, $periodLabel];
        }

        if ($period === 'monthly') {
            $start = $refDate->copy()->startOfMonth();
            $end = $refDate->copy()->endOfMonth();
            $periodLabel = $refDate->translatedFormat('M Y');

            return [$period, $refDate, $start, $end, $periodLabel];
        }

        $start = $refDate->copy()->startOfDay();
        $end = $refDate->copy()->endOfDay();
        $periodLabel = $refDate->translatedFormat('d M Y');

        return [$period, $refDate, $start, $end, $periodLabel];
    }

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
