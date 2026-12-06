<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Book;
use Illuminate\Http\Request;

class BookController extends Controller
{
    public function index(Request $request)
    {
        $query = Book::with('category');

        if ($request->filled('category_id')) {
            $query->where('category_id', $request->category_id);
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('title', 'like', "%{$search}%")
                    ->orWhere('author', 'like', "%{$search}%")
                    ->orWhereHas('category', function ($catQ) use ($search) {
                        $catQ->where('name_ar', 'like', "%{$search}%")
                            ->orWhere('name_en', 'like', "%{$search}%");
                    });
            });
        }

        $favoriteIds = $this->resolveFavoriteIds($request);
        $paginator = $query->latest()->paginate((int) $request->input('per_page', 15));

        $items = $paginator->getCollection()->map(function (Book $book) use ($favoriteIds) {
            return $this->formatBook($book, in_array($book->id, $favoriteIds, true));
        });

        return response()->json([
            'data' => $items,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page'    => $paginator->lastPage(),
                'per_page'     => $paginator->perPage(),
                'total'        => $paginator->total(),
            ],
        ]);
    }

    public function show(Request $request, Book $book)
    {
        $favoriteIds = $this->resolveFavoriteIds($request);

        return response()->json([
            'data' => $this->formatBook($book->load('category'), in_array($book->id, $favoriteIds, true)),
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'title'              => 'required|string|max:255',
            'author'             => 'required|string|max:255',
            'category_id'        => 'required|exists:categories,id',
            'available_quantity' => 'required_without:stock_quantity|integer|min:0',
            'stock_quantity'     => 'required_without:available_quantity|integer|min:0',
            'price'              => 'required|numeric|min:0',
            'description'        => 'nullable|string',
            'cover_url'          => 'nullable|string|max:500',
        ]);

        $qty = $validated['available_quantity'] ?? $validated['stock_quantity'] ?? 0;

        $book = Book::create([
            'title'          => $validated['title'],
            'author'         => $validated['author'],
            'category_id'    => $validated['category_id'],
            'stock_quantity' => $qty,
            'price'          => $validated['price'],
            'description'    => $validated['description'] ?? null,
            'cover_url'      => $validated['cover_url'] ?? null,
        ]);

        return response()->json([
            'data' => $this->formatBook($book->load('category'), false),
        ], 201);
    }

    public function update(Request $request, Book $book)
    {
        $validated = $request->validate([
            'title'              => 'sometimes|required|string|max:255',
            'author'             => 'sometimes|required|string|max:255',
            'category_id'        => 'sometimes|required|exists:categories,id',
            'available_quantity' => 'sometimes|integer|min:0',
            'stock_quantity'     => 'sometimes|integer|min:0',
            'price'              => 'sometimes|required|numeric|min:0',
            'description'        => 'sometimes|nullable|string',
            'cover_url'          => 'sometimes|nullable|string|max:500',
        ]);

        if (array_key_exists('available_quantity', $validated)) {
            $validated['stock_quantity'] = $validated['available_quantity'];
            unset($validated['available_quantity']);
        }

        $book->update($validated);

        return response()->json([
            'data' => $this->formatBook($book->fresh('category'), false),
        ]);
    }

    public function updateStock(Request $request, Book $book)
    {
        $validated = $request->validate([
            'available_quantity' => 'required|integer|min:0',
        ]);

        $book->update([
            'stock_quantity' => $validated['available_quantity'],
        ]);

        return response()->json([
            'data' => $this->formatBook($book->fresh('category'), false),
        ]);
    }

    private function resolveFavoriteIds(Request $request): array
    {
        $user = $request->user('sanctum');
        if (! $user) {
            return [];
        }

        return $user->favorites()->pluck('books.id')->all();
    }

    private function formatBook(Book $book, bool $isFavorite): array
    {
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
            'is_favorite'        => $isFavorite,
        ];
    }
}