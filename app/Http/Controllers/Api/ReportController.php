<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderItem;
use Carbon\Carbon;
use Illuminate\Http\Request;

class ReportController extends Controller
{
    public function summary(Request $request)
    {
        $validated = $request->validate([
            'from' => 'nullable|date_format:Y-m-d',
            'to'   => 'nullable|date_format:Y-m-d|after_or_equal:from',
        ]);

        $toDate = $validated['to'] ?? now()->format('Y-m-d');
        $fromDate = $validated['from'] ?? now()->subDays(29)->format('Y-m-d');

        $from = $fromDate . ' 00:00:00';
        $to   = $toDate . ' 23:59:59';

        $user = $request->user();

        $ordersQuery = Order::with('items.book.category')->whereBetween('created_at', [$from, $to]);
        if ($user->role !== 'owner') {
            $ordersQuery->where('user_id', $user->id);
        }

        $orders = $ordersQuery->get();

        $totalOrdersCount = $orders->count();
        $paidOrdersCount = $orders->where('payment_status', 'paid')->count();
        $unpaidOrdersCount = $orders->where('payment_status', 'unpaid')->count();

        $totalBorrowedBooksCount = 0;
        $totalValue = 0.0;

        foreach ($orders as $order) {
            foreach ($order->items as $item) {
                $totalBorrowedBooksCount += (int) $item->quantity;
                $totalValue += ((float) $item->unit_price * (int) $item->quantity);
            }
        }

        $statusBreakdown = [
            'preparing' => $orders->where('status', 'preparing')->count(),
            'sent'      => $orders->where('status', 'sent')->count(),
            'received'  => $orders->where('status', 'received')->count(),
            'rejected'  => $orders->where('status', 'rejected')->count(),
        ];

        $timeSeries = $orders
            ->groupBy(fn (Order $o) => $o->created_at->format('Y-m-d'))
            ->sortKeys()
            ->map(function ($dayOrders, $dateKey) {
                $booksCount = $dayOrders->sum(fn (Order $o) => $o->items->sum('quantity'));
                return [
                    'label'                => Carbon::parse($dateKey)->format('M d'),
                    'orders_count'         => $dayOrders->count(),
                    'borrowed_books_count' => (int) $booksCount,
                ];
            })
            ->values()
            ->all();

        $itemsQuery = OrderItem::with('book.category')->whereHas('order', function ($q) use ($from, $to, $user) {
            $q->whereBetween('created_at', [$from, $to]);
            if ($user->role !== 'owner') {
                $q->where('user_id', $user->id);
            }
        });

        $categoryStats = $itemsQuery->get()
            ->filter(fn (OrderItem $item) => $item->book && $item->book->category)
            ->groupBy(fn (OrderItem $item) => $item->book->category_id)
            ->map(function ($catItems) {
                $category = $catItems->first()->book->category;
                return [
                    'category_id'          => $category->id,
                    'name_ar'              => $category->name_ar,
                    'name_en'              => $category->name_en,
                    'borrowed_books_count' => (int) $catItems->sum('quantity'),
                    'orders_count'         => $catItems->pluck('order_id')->unique()->count(),
                ];
            })
            ->values()
            ->all();

        return response()->json([
            'data' => [
                'from_date'                  => $fromDate,
                'to_date'                    => $toDate,
                'total_orders_count'         => $totalOrdersCount,
                'total_borrowed_books_count' => $totalBorrowedBooksCount,
                'total_value'                => number_format($totalValue, 2, '.', ''),
                'paid_orders_count'          => $paidOrdersCount,
                'unpaid_orders_count'        => $unpaidOrdersCount,
                'status_breakdown'           => $statusBreakdown,
                'time_series'                => $timeSeries,
                'category_stats'             => $categoryStats,
            ],
        ]);
    }
}