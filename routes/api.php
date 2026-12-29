<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BookController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\FavoriteController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\OrderController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\WalletController;
use Illuminate\Support\Facades\Route;

// 1. Readiness & Auth (Public)
Route::get('/health', function () {
    return response()->json([
        'status'    => 'ok',
        'service'   => 'kitabi-api',
        'timestamp' => now()->toIso8601ZuluString(),
    ]);
});

// Registration (Direct + Hardened 2-Step OTP)
Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:otp-send');
Route::post('/register/send-otp', [AuthController::class, 'sendRegistrationOtp'])->middleware('throttle:otp-send');
Route::post('/register/verify-otp', [AuthController::class, 'verifyRegistrationOtp'])->middleware('throttle:otp-verify');

// Login & Hardened Password Recovery (OTP)
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:auth-login');
Route::post('/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:otp-send');
Route::post('/verify-otp', [AuthController::class, 'verifyOtp'])->middleware('throttle:otp-verify');
Route::post('/reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:otp-verify');

// Public/Sanctum Browsing
Route::get('/categories', [CategoryController::class, 'index']);
Route::get('/books', [BookController::class, 'index']);
Route::get('/books/{book}', [BookController::class, 'show']);

// 2. Authenticated Routes (Sanctum)
Route::middleware('auth:sanctum')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/user', [AuthController::class, 'user']);
    Route::put('/profile', [AuthController::class, 'updateProfile']);
    Route::post('/profile', [AuthController::class, 'updateProfile']);

    // Favorites (Borrower)
    Route::get('/favorites', [FavoriteController::class, 'index']);
    Route::post('/favorites/{book}/toggle', [FavoriteController::class, 'toggle']);

    // Orders (Borrower & Single Order View)
    Route::post('/orders', [OrderController::class, 'store']);
    Route::get('/orders', [OrderController::class, 'index']);
    Route::get('/orders/{order}', [OrderController::class, 'show']);
    Route::patch('/orders/{order}/status', [OrderController::class, 'updateBorrowerStatus']);
    Route::post('/orders/{order}/cancel', [OrderController::class, 'cancel']);

    // Notifications
    Route::get('/notifications', [NotificationController::class, 'index']);
    Route::post('/notifications/check-deadlines', [NotificationController::class, 'checkDeadlines']);
    Route::patch('/notifications/{id}/read', [NotificationController::class, 'markAsRead']);
    Route::patch('/notifications/read-all', [NotificationController::class, 'markAllAsRead']);

    // Wallet (Borrower)
    Route::get('/wallet', [WalletController::class, 'index']);
    Route::post('/wallet/topup-requests', [WalletController::class, 'storeTopupRequest']);

    // Reports Summary
    Route::get('/reports/summary', [ReportController::class, 'summary']);

    // 3. Single Library Owner Routes
    Route::prefix('owner')->middleware('role:owner')->group(function () {
        Route::post('/books', [BookController::class, 'store']);
        Route::put('/books/{book}', [BookController::class, 'update']);
        Route::post('/books/{book}', [BookController::class, 'update']);
        Route::patch('/books/{book}/stock', [BookController::class, 'updateStock']);

        Route::get('/orders', [OrderController::class, 'ownerIndex']);
        Route::patch('/orders/{order}/status', [OrderController::class, 'updateOwnerStatus']);
        Route::post('/orders/{order}/reject', [OrderController::class, 'reject']);
        Route::patch('/orders/{order}/payment-status', [OrderController::class, 'updatePaymentStatus']);

        // Wallet Top-Up Review (Owner)
        Route::get('/wallet/topup-requests', [WalletController::class, 'ownerIndex']);
        Route::post('/wallet/topup-requests/{topupRequest}/approve', [WalletController::class, 'approve']);
        Route::post('/wallet/topup-requests/{topupRequest}/reject', [WalletController::class, 'reject']);
    });
});
