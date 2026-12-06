<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Book;
use Illuminate\Http\Request;

class FavoriteController extends Controller
{
    public function index(Request $request)
    {
        $favorites = $request->user()->favorites()->with('category')->get()->map(function (Book $book) {
            return [
                'id'                 => $book->id,
                'title'              => $book->title,
                'author'             => $book->author,
                'category_id'        => $book->category_id,
                'category_name_ar'   => $book->category?->name_ar,
                'category_name_en'   => $book->category?->name_en,
                'available_quantity' => (int) $book->stock_quantity,
                'price'              => number_format((float) $book->price, 2, '.', ''),
                'description'        => $book->description,
                'cover_url'          => $book->cover_url,
                'is_favorite'        => true,
            ];
        });

        return response()->json([
            'data' => $favorites,
        ]);
    }

    public function toggle(Request $request, Book $book)
    {
        $result = $request->user()->favorites()->toggle($book->id);
        $added = count($result['attached']) > 0;

        return response()->json([
            'data' => [
                'is_favorite' => $added,
            ],
        ]);
    }
}