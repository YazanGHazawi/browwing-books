<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BookController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\FavoriteController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\OrderController;
use App\Http\Controllers\Api\ReportController;
use Illuminate\Support\Facades\Route;

// 1. Readiness & Auth (Public)
Route::get('/health', function () {
    return response()->json([
        'status'    => 'ok',
        'service'   => 'kitabi-api',
        'timestamp' => now()->toIso8601ZuluString(),
    ]);
});

Route::post('/register', [AuthController::class, 'register']);
Route::post('/login', [AuthController::class, 'login']);

// Public/Sanctum Browsing
Route::get('/categories', [CategoryController::class, 'index']);
Route::get('/books', [BookController::class, 'index']);
Route::get('/books/{book}', [BookController::class, 'show']);

// 2. Authenticated Routes (Sanctum)
Route::middleware('auth:sanctum')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/user', [AuthController::class, 'user']);
    Route::put('/profile', [AuthController::class, 'updateProfile']);

    // Favorites (Borrower)
    Route::get('/favorites', [FavoriteController::class, 'index']);
    Route::post('/favorites/{book}/toggle', [FavoriteController::class, 'toggle']);

    // Orders (Borrower & Single Order View)
    Route::post('/orders', [OrderController::class, 'store']);
    Route::get('/orders', [OrderController::class, 'index']);
    Route::get('/orders/{order}', [OrderController::class, 'show']);
    Route::patch('/orders/{order}/status', [OrderController::class, 'updateBorrowerStatus']);

    // Notifications
    Route::get('/notifications', [NotificationController::class, 'index']);
    Route::patch('/notifications/{id}/read', [NotificationController::class, 'markAsRead']);
    Route::patch('/notifications/read-all', [NotificationController::class, 'markAllAsRead']);

    // Reports Summary
    Route::get('/reports/summary', [ReportController::class, 'summary']);

    // 3. Owner Routes
    Route::prefix('owner')->middleware('role:owner')->group(function () {
        Route::post('/books', [BookController::class, 'store']);
        Route::put('/books/{book}', [BookController::class, 'update']);
        Route::patch('/books/{book}/stock', [BookController::class, 'updateStock']);

        Route::get('/orders', [OrderController::class, 'ownerIndex']);
        Route::patch('/orders/{order}/status', [OrderController::class, 'updateOwnerStatus']);
        Route::patch('/orders/{order}/payment-status', [OrderController::class, 'updatePaymentStatus']);
    });
});