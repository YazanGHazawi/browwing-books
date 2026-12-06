<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Category;

class CategoryController extends Controller
{
    public function index()
    {
        $categories = Category::withCount('books')->get()->map(function (Category $cat) {
            return [
                'id'          => $cat->id,
                'name_ar'     => $cat->name_ar,
                'name_en'     => $cat->name_en,
                'icon_key'    => $cat->icon_key,
                'books_count' => (int) $cat->books_count,
            ];
        });

        return response()->json([
            'data' => $categories,
        ]);
    }
}