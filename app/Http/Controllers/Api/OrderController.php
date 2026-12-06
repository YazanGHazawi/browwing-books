<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\OrderService;
use Illuminate\Http\Request;

class OrderController extends Controller
{
    public function __construct(protected OrderService $orderService) {}

    public function index(Request $request)
    {
        $orders = Order::with(['user', 'items.book'])
            ->where('user_id', $request->user()->id)
            ->latest()
            ->get()
            ->map(fn (Order $order) => $this->formatOrder($order));

        return response()->json([
            'data' => $orders,
        ]);
    }

    public function ownerIndex(Request $request)
    {
        $query = Order::with(['user', 'items.book'])->latest();

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('payment_status')) {
            $query->where('payment_status', $request->payment_status);
        }

        $orders = $query->get()->map(fn (Order $order) => $this->formatOrder($order));

        return response()->json([
            'data' => $orders,
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'location'            => 'required_without:location_details|string|max:500',
            'location_details'    => 'required_without:location|string|max:500',
            'payment_info'        => 'required|string|max:255',
            'items'               => 'required|array|min:1',
            'items.*.book_id'     => 'required|exists:books,id',
            'items.*.quantity'    => 'required|integer|min:1',
            'items.*.return_date' => 'required|date_format:Y-m-d|after_or_equal:today',
        ]);

        $order = $this->orderService->createOrder($request->user(), $validated);

        return response()->json([
            'data' => $this->formatOrder($order),
        ], 201);
    }

    public function show(Request $request, Order $order)
    {
        $user = $request->user();

        if ($user->role !== 'owner' && $order->user_id !== $user->id) {
            return response()->json([
                'message' => 'Forbidden.',
            ], 403);
        }

        return response()->json([
            'data' => $this->formatOrder($order->load(['user', 'items.book'])),
        ]);
    }

    public function updateBorrowerStatus(Request $request, Order $order)
    {
        if ($order->user_id !== $request->user()->id) {
            return response()->json([
                'message' => 'Forbidden.',
            ], 403);
        }

        $validated = $request->validate([
            'status' => 'required|in:preparing,sent,received',
        ]);

        $updated = $this->orderService->updateStatusByBorrower($order, $validated['status']);

        return response()->json([
            'data' => $this->formatOrder($updated),
        ]);
    }

    public function updateOwnerStatus(Request $request, Order $order)
    {
        $validated = $request->validate([
            'status' => 'required|in:preparing,sent,received',
        ]);

        $updated = $this->orderService->updateStatusByOwner($order, $validated['status']);

        return response()->json([
            'data' => $this->formatOrder($updated),
        ]);
    }

    public function updatePaymentStatus(Request $request, Order $order)
    {
        $validated = $request->validate([
            'payment_status' => 'required|in:unpaid,paid',
        ]);

        $updated = $this->orderService->updatePaymentStatus($order, $validated['payment_status']);

        return response()->json([
            'data' => $this->formatOrder($updated),
        ]);
    }

    private function formatOrder(Order $order): array
    {
        $total = $order->items->sum(fn ($item) => (float) $item->unit_price * (int) $item->quantity);

        return [
            'id'             => $order->id,
            'order_number'   => $order->order_number ?? ('KTB-' . (1000 + $order->id)),
            'borrower_id'    => $order->user_id,
            'borrower_name'  => $order->user?->name,
            'borrower_phone' => $order->user?->phone,
            'location'       => $order->location_details,
            'payment_info'   => $order->payment_info,
            'status'         => $order->status,
            'payment_status' => $order->payment_status,
            'stock_deducted' => (bool) $order->stock_deducted,
            'total_price'    => number_format($total, 2, '.', ''),
            'created_at'     => optional($order->created_at)->toIso8601ZuluString(),
            'items'          => $order->items->map(function ($item) {
                return [
                    'id'             => $item->id,
                    'book_id'        => $item->book_id,
                    'book_title'     => $item->book?->title,
                    'book_author'    => $item->book?->author,
                    'book_cover_url' => $item->book?->cover_url,
                    'quantity'       => (int) $item->quantity,
                    'unit_price'     => number_format((float) $item->unit_price, 2, '.', ''),
                    'return_date'    => optional($item->return_date)->format('Y-m-d'),
                ];
            })->values()->all(),
        ];
    }
}