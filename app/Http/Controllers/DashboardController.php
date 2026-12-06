<?php

namespace App\Http\Controllers;

use App\Models\Book;
use App\Models\Category;
use App\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Session;

class DashboardController extends Controller
{
    public function switchLanguage(string $locale)
    {
        if (! in_array($locale, ['ar', 'en'])) {
            $locale = 'ar';
        }

        Session::put('locale', $locale);
        App::setLocale($locale);

        return redirect()->back();
    }

    public function index(Request $request)
    {
        $from = $request->input('from', now()->startOfMonth()->toDateString());
        $to   = $request->input('to', now()->endOfMonth()->toDateString());

        $categories = Category::withCount('books')->get();
        $books      = Book::with('category')->latest()->get();
        $orders     = Order::with(['user', 'items.book'])->latest()->get();

        $ordersCount = Order::whereBetween('created_at', ["{$from} 00:00:00", "{$to} 23:59:59"])->count();
        $borrowedBooksCount = (int) \App\Models\OrderItem::whereHas('order', function ($q) use ($from, $to) {
            $q->whereBetween('created_at', ["{$from} 00:00:00", "{$to} 23:59:59"]);
        })->sum('quantity');

        return view('dashboard', compact(
            'categories',
            'books',
            'orders',
            'from',
            'to',
            'ordersCount',
            'borrowedBooksCount'
        ));
    }
}
