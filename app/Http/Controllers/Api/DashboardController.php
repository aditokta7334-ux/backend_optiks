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
        $period = $request->input('period', 'daily');
        if (! in_array($period, ['daily', 'monthly', 'yearly'], true)) {
            $period = 'daily';
        }

        try {
            $refDate = $request->filled('date')
                ? Carbon::parse($request->input('date'))
                : Carbon::today();
        } catch (\Throwable) {
            $refDate = Carbon::today();
        }

        $hasCompanyColumn = Schema::hasColumn('orders', 'company_id');
        $companyId = $request->filled('company_id') && is_numeric($request->input('company_id'))
            ? (int) $request->input('company_id')
            : null;
        $selectedCompany = ($companyId && Schema::hasTable('companies'))
            ? Company::find($companyId)
            : null;
        $activeCompanyId = ($hasCompanyColumn && $companyId) ? $companyId : null;

        $orderQuery = function () use ($activeCompanyId) {
            $q = Order::query();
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

        if ($period === 'yearly') {
            $start = $refDate->copy()->startOfYear();
            $end = $refDate->copy()->endOfYear();
            $periodOrders = $yearOrders;
            $periodLabel = $refDate->format('Y');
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
            $start = $refDate->copy()->startOfMonth();
            $end = $refDate->copy()->endOfMonth();
            $periodOrders = $monthOrders;
            $periodLabel = $refDate->translatedFormat('M Y');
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
            $start = $refDate->copy()->startOfDay();
            $end = $refDate->copy()->endOfDay();
            $periodOrders = $dayOrders;
            $periodLabel = $refDate->translatedFormat('d M Y');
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
        $lowStockProducts = Product::whereColumn('current_stock', '<=', 'min_stock_alert')
            ->where('is_active', true)
            ->with('category')
            ->take(8)
            ->get();
        $lowStockCount = Product::whereColumn('current_stock', '<=', 'min_stock_alert')
            ->where('is_active', true)
            ->count();

        $companies = Schema::hasTable('companies')
            ? Company::where('is_active', true)->orderBy('id')->get(['id', 'name', 'code'])
            : collect();

        $topPointCustomers = Schema::hasColumn('customers', 'points')
            ? Customer::where('points', '>', 0)
                ->orderByDesc('points')
                ->orderByDesc('updated_at')
                ->take(10)
                ->get(['id', 'customer_code', 'name', 'phone', 'points'])
            : collect();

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
}
