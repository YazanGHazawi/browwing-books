<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Book;
use App\Models\Category;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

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
        $owner = $this->resolveLibraryOwner();
        $perPage = max(1, min(200, (int) $request->input('per_page', 100)));
        $paginator = $query->latest()->paginate($perPage);

        $items = $paginator->getCollection()->map(function (Book $book) use ($favoriteIds, $owner) {
            return $this->formatBook($book, in_array($book->id, $favoriteIds, true), $owner);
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
        $owner = $this->resolveLibraryOwner();

        return response()->json([
            'data' => $this->formatBook(
                $book->load('category'),
                in_array($book->id, $favoriteIds, true),
                $owner
            ),
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'title'              => 'required|string|max:255',
            'author'             => 'required|string|max:255',
            'category_id'        => 'nullable|integer',
            'category_name'      => 'nullable|string|max:120',
            'category_icon_key'  => 'nullable|string|max:64',
            'available_quantity' => 'required_without:stock_quantity|integer|min:0',
            'stock_quantity'     => 'required_without:available_quantity|integer|min:0',
            'price'              => 'required|numeric|min:0',
            'description'        => 'nullable|string',
            'cover_url'          => 'nullable|string|max:500',
            'cover_image'        => 'nullable|image|max:5120',
        ]);

        $categoryId = $this->resolveOrCreateCategory($validated);
        $qty = $validated['available_quantity'] ?? $validated['stock_quantity'] ?? 0;

        $coverUrl = $validated['cover_url'] ?? null;
        if ($request->hasFile('cover_image')) {
            $storedPath = $request->file('cover_image')->store('books', 'public');
            $coverUrl = '/storage/' . $storedPath;
        }

        $book = Book::create([
            'title'          => trim($validated['title']),
            'author'         => trim($validated['author']),
            'category_id'    => $categoryId,
            'stock_quantity' => $qty,
            'price'          => $validated['price'],
            'description'    => $validated['description'] ?? null,
            'cover_url'      => $coverUrl,
        ]);

        return response()->json([
            'data' => $this->formatBook($book->load('category'), false, $this->resolveLibraryOwner()),
        ], 201);
    }

    public function update(Request $request, Book $book)
    {
        $validated = $request->validate([
            'title'              => 'sometimes|required|string|max:255',
            'author'             => 'sometimes|required|string|max:255',
            'category_id'        => 'sometimes|nullable|integer',
            'category_name'      => 'sometimes|nullable|string|max:120',
            'category_icon_key'  => 'sometimes|nullable|string|max:64',
            'available_quantity' => 'sometimes|integer|min:0',
            'stock_quantity'     => 'sometimes|integer|min:0',
            'price'              => 'sometimes|required|numeric|min:0',
            'description'        => 'sometimes|nullable|string',
            'cover_url'          => 'sometimes|nullable|string|max:500',
            'cover_image'        => 'sometimes|nullable|image|max:5120',
        ]);

        $updateData = [];
        if (array_key_exists('title', $validated)) {
            $updateData['title'] = trim($validated['title']);
        }
        if (array_key_exists('author', $validated)) {
            $updateData['author'] = trim($validated['author']);
        }
        if (
            ! empty($validated['category_name']) ||
            (isset($validated['category_id']) && (int) $validated['category_id'] > 0)
        ) {
            $updateData['category_id'] = $this->resolveOrCreateCategory($validated);
        }
        if (array_key_exists('available_quantity', $validated)) {
            $updateData['stock_quantity'] = $validated['available_quantity'];
        } elseif (array_key_exists('stock_quantity', $validated)) {
            $updateData['stock_quantity'] = $validated['stock_quantity'];
        }
        if (array_key_exists('price', $validated)) {
            $updateData['price'] = $validated['price'];
        }
        if (array_key_exists('description', $validated)) {
            $updateData['description'] = $validated['description'];
        }

        if ($request->hasFile('cover_image')) {
            $this->deleteStoredMedia($book->cover_url);
            $storedPath = $request->file('cover_image')->store('books', 'public');
            $updateData['cover_url'] = '/storage/' . $storedPath;
        } elseif (array_key_exists('cover_url', $validated)) {
            $newCover = $validated['cover_url'];
            if ($newCover === null || trim((string) $newCover) === '') {
                $this->deleteStoredMedia($book->cover_url);
                $updateData['cover_url'] = null;
            } else {
                $updateData['cover_url'] = trim((string) $newCover);
            }
        }

        $book->update($updateData);

        return response()->json([
            'data' => $this->formatBook($book->fresh('category'), false, $this->resolveLibraryOwner()),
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
            'data' => $this->formatBook($book->fresh('category'), false, $this->resolveLibraryOwner()),
        ]);
    }

    private function resolveOrCreateCategory(array $validated): int
    {
        $typedName = isset($validated['category_name']) ? trim((string) $validated['category_name']) : '';
        $iconKey = isset($validated['category_icon_key']) && trim((string) $validated['category_icon_key']) !== ''
            ? trim((string) $validated['category_icon_key'])
            : 'bookOpen';

        if ($typedName !== '') {
            $lower = mb_strtolower($typedName, 'UTF-8');
            $existing = Category::query()
                ->whereRaw('LOWER(name_ar) = ?', [$lower])
                ->orWhereRaw('LOWER(name_en) = ?', [$lower])
                ->first();

            if ($existing) {
                if (! empty($validated['category_icon_key']) && $existing->icon_key !== $iconKey) {
                    $existing->update(['icon_key' => $iconKey]);
                }
                return (int) $existing->id;
            }

            $baseSlug = Str::slug($typedName);
            if ($baseSlug === '') {
                $baseSlug = 'category-' . Str::lower(Str::random(6));
            }
            $slug = $baseSlug;
            $suffix = 2;
            while (Category::where('slug', $slug)->exists()) {
                $slug = $baseSlug . '-' . $suffix;
                $suffix++;
            }

            $created = Category::create([
                'name_ar'  => $typedName,
                'name_en'  => $typedName,
                'icon_key' => $iconKey,
                'slug'     => $slug,
            ]);

            return (int) $created->id;
        }

        $categoryId = isset($validated['category_id']) ? (int) $validated['category_id'] : 0;
        if ($categoryId > 0 && Category::where('id', $categoryId)->exists()) {
            return $categoryId;
        }

        $msg = app()->getLocale() === 'ar'
            ? 'يرجى تحديد أو كتابة تصنيف الكتاب.'
            : 'Please select or enter a book category.';
        throw ValidationException::withMessages(['category_name' => [$msg]]);
    }

    private function resolveFavoriteIds(Request $request): array
    {
        $user = $request->user('sanctum');
        if (! $user) {
            return [];
        }

        return $user->favorites()->pluck('books.id')->all();
    }

    private function resolveLibraryOwner(): ?User
    {
        return User::where('role', 'owner')->first();
    }

    private function deleteStoredMedia(?string $url): void
    {
        if (! is_string($url) || ! str_starts_with($url, '/storage/')) {
            return;
        }
        $relative = substr($url, strlen('/storage/'));
        if ($relative !== '') {
            Storage::disk('public')->delete($relative);
        }
    }

    private function formatBook(Book $book, bool $isFavorite, ?User $owner): array
    {
        return [
            'id'                          => $book->id,
            'title'                       => $book->title,
            'author'                      => $book->author,
            'category_id'                 => $book->category_id,
            'category_name_ar'            => $book->category?->name_ar,
            'category_name_en'            => $book->category?->name_en,
            'available_quantity'          => (int) $book->stock_quantity,
            'price'                       => number_format((float) $book->price, 2, '.', ''),
            'description'                 => $book->description,
            'cover_url'                   => $book->cover_url,
            'is_favorite'                 => $isFavorite,
            'library_name'                => $owner?->name,
            'library_location'            => $owner?->location_details,
            'library_latitude'            => $owner?->latitude,
            'library_longitude'           => $owner?->longitude,
            'library_sham_cash_image_url' => $owner?->sham_cash_image_url,
        ];
    }
}
