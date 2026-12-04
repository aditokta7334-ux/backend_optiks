<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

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

        // Hitung data untuk Harian, Bulanan, dan Tahunan terhadap tanggal acuan
        $dayOrders = Order::whereDate('order_date', $refDate)->get();
        $todaySales = (float) $dayOrders->sum('net_total');
        $todayOrdersCount = $dayOrders->count();

        $monthOrders = Order::whereYear('order_date', $refDate->year)
            ->whereMonth('order_date', $refDate->month)
            ->get();
        $monthSales = (float) $monthOrders->sum('net_total');
        $monthOrdersCount = $monthOrders->count();

        $yearOrders = Order::whereYear('order_date', $refDate->year)->get();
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
                $mTotal = Order::whereYear('order_date', $refDate->year)
                    ->whereMonth('order_date', $m)
                    ->sum('net_total');
                $mCount = Order::whereYear('order_date', $refDate->year)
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
                $mTotal = Order::whereYear('order_date', $monthDate->year)
                    ->whereMonth('order_date', $monthDate->month)
                    ->sum('net_total');
                $mCount = Order::whereYear('order_date', $monthDate->year)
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
                $dayTotal = Order::whereDate('order_date', $date)->sum('net_total');
                $dayCount = Order::whereDate('order_date', $date)->count();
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
        $totalBalanceDue = (float) Order::where('payment_status', '!=', 'paid')
            ->where('balance_due', '>', 0)
            ->sum('balance_due');

        // Pipeline Status Order Kacamata pada periode terpilih
        $pendingLabCount = Order::whereBetween('order_date', [$start, $end])
            ->whereIn('order_status', ['pending_lab', 'in_process'])
            ->count();
        $readyForPickupCount = Order::whereBetween('order_date', [$start, $end])
            ->where('order_status', 'ready_for_pickup')
            ->count();

        $pipeline = [
            'pending_lab' => Order::whereBetween('order_date', [$start, $end])
                ->where('order_status', 'pending_lab')
                ->count(),
            'in_process' => Order::whereBetween('order_date', [$start, $end])
                ->where('order_status', 'in_process')
                ->count(),
            'ready_for_pickup' => $readyForPickupCount,
            'completed' => Order::whereBetween('order_date', [$start, $end])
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

        return response()->json([
            'success' => true,
            'data' => [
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
