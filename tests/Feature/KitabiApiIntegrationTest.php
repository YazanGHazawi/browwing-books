<?php

namespace Tests\Feature;

use App\Models\Book;
use App\Models\OtpCode;
use App\Models\User;
use App\Services\OtpService;
use Database\Seeders\LibrarianSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class KitabiApiIntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_health_endpoint_responds_ok(): void
    {
        $this->getJson('/api/health')
            ->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('service', 'kitabi-api');
    }

    public function test_full_end_to_end_live_flow_for_owner_and_borrower(): void
    {
        Storage::fake('public');

        // 1. Seed the single Library Owner (no fake books, borrowers, or orders)
        $this->seed(LibrarianSeeder::class);
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('books', 0);

        // 2. Owner signs in and configures real library map coordinates + Sham Cash image
        $ownerLogin = $this->postJson('/api/login', [
            'phone'    => '0999999999',
            'password' => '123456',
        ])->assertOk();

        $ownerToken = $ownerLogin->json('data.token');
        $this->assertNotEmpty($ownerToken);
        $this->assertSame('owner', $ownerLogin->json('data.user.role'));

        $tinyPng = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
        $shamCashFile = UploadedFile::fake()->createWithContent('sham_cash_qr.png', $tinyPng);
        $profileRes = $this->withToken($ownerToken)->post('/api/profile', [
            '_method'         => 'PUT',
            'name'            => 'مكتبة النور الثقافية',
            'location'        => 'دمشق - البرامكة',
            'latitude'        => 33.5138,
            'longitude'       => 36.2765,
            'sham_cash_image' => $shamCashFile,
        ], ['Accept' => 'application/json'])->assertOk();

        $profileRes->assertJsonPath('data.latitude', 33.5138);
        $profileRes->assertJsonPath('data.longitude', 36.2765);
        $shamCashUrl = $profileRes->json('data.sham_cash_image_url');
        $this->assertStringStartsWith('/storage/sham_cash/', $shamCashUrl);

        // 3. Owner creates a book with a brand-new typed custom category, icon, SYP price & uploaded cover
        $coverFile = UploadedFile::fake()->createWithContent('book_cover.png', $tinyPng);
        $bookCreate = $this->withToken($ownerToken)->post('/api/owner/books', [
            'title'              => 'مقدمة ابن خلدون',
            'author'             => 'ابن خلدون',
            'category_name'      => 'التاريخ والحضارة',
            'category_icon_key'  => 'scroll',
            'available_quantity' => 5,
            'price'              => 15000,
            'description'        => 'طبعة محققة كاملة.',
            'cover_image'        => $coverFile,
        ], ['Accept' => 'application/json'])->assertCreated();

        $bookId = $bookCreate->json('data.id');
        $bookCreate->assertJsonPath('data.category_name_ar', 'التاريخ والحضارة');
        $bookCreate->assertJsonPath('data.available_quantity', 5);
        $bookCreate->assertJsonPath('data.library_location', 'دمشق - البرامكة');
        $bookCreate->assertJsonPath('data.library_sham_cash_image_url', $shamCashUrl);
        $this->assertStringStartsWith('/storage/books/', $bookCreate->json('data.cover_url'));

        // Category created cleanly & listed
        $this->getJson('/api/categories')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.icon_key', 'scroll');

        // 4. Customer 2-step OTP Registration (OTP stays strictly on backend — NEVER in JSON response!)
        config(['app.debug' => true]);
        $capturedOtps = [];
        OtpService::$testDeliveryObserver = function (string $phone, string $purpose, string $code) use (&$capturedOtps): void {
            $capturedOtps["{$phone}:{$purpose}"] = $code;
        };

        try {
            $sendReg = $this->postJson('/api/register/send-otp', [
                'name'                  => 'نور الهدى',
                'phone'                 => '0955112233',
                'password'              => 'secret123',
                'password_confirmation' => 'secret123',
                'role'                  => 'borrower',
            ], ['Accept-Language' => 'ar'])->assertOk();

            $sendReg->assertJsonMissingPath('data.debug_otp');
            $sendReg->assertJsonMissingPath('data.otp');
            $sendReg->assertJsonMissingPath('data.code');

            $regPlainOtp = $capturedOtps['0955112233:' . OtpCode::PURPOSE_REGISTER] ?? '';
            $this->assertMatchesRegularExpression('/^\d{6}$/', $regPlainOtp);

            // DB must store HMAC-SHA256 hash, NEVER plaintext 6-digit OTP
            $regRecord = OtpCode::where('phone', '0955112233')
                ->where('purpose', OtpCode::PURPOSE_REGISTER)
                ->firstOrFail();
            $this->assertNotSame($regPlainOtp, $regRecord->code);
            $this->assertSame(64, strlen($regRecord->code));

            // Wrong OTP fails 422
            $this->postJson('/api/register/verify-otp', [
                'name'                  => 'نور الهدى',
                'phone'                 => '0955112233',
                'password'              => 'secret123',
                'password_confirmation' => 'secret123',
                'otp'                   => '000000',
            ], ['Accept-Language' => 'ar'])->assertUnprocessable()->assertJsonValidationErrors(['otp']);

            // Correct OTP creates borrower without issuing a token
            $verifyReg = $this->postJson('/api/register/verify-otp', [
                'name'                  => 'نور الهدى',
                'phone'                 => '0955112233',
                'password'              => 'secret123',
                'password_confirmation' => 'secret123',
                'otp'                   => $regPlainOtp,
            ])->assertCreated();

            $verifyReg->assertJsonPath('data.user.role', 'borrower');
            $this->assertNull($verifyReg->json('data.token'));

            // 5. Forgot Password -> Verify OTP -> Reset Password -> Login with new password
            $forgotRes = $this->postJson('/api/forgot-password', [
                'phone' => '0955112233',
            ])->assertOk();
            $forgotRes->assertJsonMissingPath('data.debug_otp');
            $forgotRes->assertJsonMissingPath('data.otp');

            $resetPlainOtp = $capturedOtps['0955112233:' . OtpCode::PURPOSE_PASSWORD_RESET] ?? '';
            $this->assertMatchesRegularExpression('/^\d{6}$/', $resetPlainOtp);

            $verifyReset = $this->postJson('/api/verify-otp', [
                'phone' => '0955112233',
                'otp'   => $resetPlainOtp,
            ])->assertOk();

            $resetToken = $verifyReset->json('data.reset_token');
            $this->assertNotEmpty($resetToken);

            // Reset password WITHOUT reset_token MUST be rejected (422)
            $this->postJson('/api/reset-password', [
                'phone'                 => '0955112233',
                'otp'                   => $resetPlainOtp,
                'password'              => 'newSecret999',
                'password_confirmation' => 'newSecret999',
            ])->assertUnprocessable()->assertJsonValidationErrors(['reset_token']);

            $this->postJson('/api/reset-password', [
                'phone'                 => '0955112233',
                'otp'                   => $resetPlainOtp,
                'reset_token'           => $resetToken,
                'password'              => 'newSecret999',
                'password_confirmation' => 'newSecret999',
            ])->assertOk();
        } finally {
            OtpService::$testDeliveryObserver = null;
        }

        // Customer signs in with the new password
        $borrowerLogin = $this->postJson('/api/login', [
            'phone'    => '0955112233',
            'password' => 'newSecret999',
        ])->assertOk();
        $borrowerToken = $borrowerLogin->json('data.token');

        // 6. Customer toggles favorite & submits Sham Cash order with transaction reference
        $this->withToken($borrowerToken)
            ->postJson("/api/favorites/{$bookId}/toggle")
            ->assertOk()
            ->assertJsonPath('data.is_favorite', true);

        $orderRes = $this->withToken($borrowerToken)->postJson('/api/orders', [
            'location'              => 'دمشق - المزة',
            'payment_info'          => 'شام كاش • رقم العملية: SC-884422',
            'payment_method'        => 'electronic_sham_cash',
            'transaction_reference' => 'SC-884422',
            'items'                 => [
                [
                    'book_id'     => $bookId,
                    'quantity'    => 2,
                    'return_date' => now()->addDays(7)->format('Y-m-d'),
                ],
            ],
        ])->assertCreated();

        $orderId = $orderRes->json('data.id');
        $orderRes->assertJsonPath('data.payment_method', 'electronic_sham_cash');
        $orderRes->assertJsonPath('data.transaction_reference', 'SC-884422');
        $orderRes->assertJsonPath('data.stock_deducted', false);

        // 7. Owner receives UUID database notification, marks it read, and marks order 'sent' (deducting stock once)
        $ownerNotifications = $this->withToken($ownerToken)
            ->getJson('/api/notifications')
            ->assertOk();
        $firstNoteId = $ownerNotifications->json('data.0.id');
        $this->assertIsString($firstNoteId);
        $this->assertStringContainsString('طلب استعارة جديد', $ownerNotifications->json('data.0.title_ar'));

        $this->withToken($ownerToken)
            ->patchJson("/api/notifications/{$firstNoteId}/read")
            ->assertOk()
            ->assertJsonPath('data.is_read', true);

        $this->withToken($ownerToken)
            ->patchJson("/api/owner/orders/{$orderId}/status", ['status' => 'sent'])
            ->assertOk()
            ->assertJsonPath('data.stock_deducted', true);

        $this->assertSame(3, Book::findOrFail($bookId)->stock_quantity);

        // 8. Owner marks order paid & checks reports summary
        $this->withToken($ownerToken)
            ->patchJson("/api/owner/orders/{$orderId}/payment-status", ['payment_status' => 'paid'])
            ->assertOk()
            ->assertJsonPath('data.payment_status', 'paid');

        $this->withToken($ownerToken)
            ->getJson('/api/reports/summary')
            ->assertOk()
            ->assertJsonPath('data.total_orders_count', 1)
            ->assertJsonPath('data.total_borrowed_books_count', 2)
            ->assertJsonPath('data.paid_orders_count', 1);

        // 9. Borrower cannot cancel an already-sent order (422), but CAN cancel a pending ('preparing') order
        $this->withToken($borrowerToken)
            ->postJson("/api/orders/{$orderId}/cancel", [], ['Accept-Language' => 'ar'])
            ->assertUnprocessable();

        $pendingOrder = $this->withToken($borrowerToken)->postJson('/api/orders', [
            'location'       => 'دمشق - المزة',
            'payment_info'   => 'الدفع عند الاستلام',
            'payment_method' => 'cash_on_delivery',
            'items'          => [
                [
                    'book_id'     => $bookId,
                    'quantity'    => 1,
                    'return_date' => now()->addDays(4)->format('Y-m-d'),
                ],
            ],
        ])->assertCreated();

        $pendingId = $pendingOrder->json('data.id');
        $this->withToken($borrowerToken)
            ->postJson("/api/orders/{$pendingId}/cancel", [], ['Accept-Language' => 'ar'])
            ->assertOk();

        $this->assertDatabaseMissing('orders', ['id' => $pendingId]);
    }

    public function test_wallet_topup_approval_rejection_and_wallet_order_refund(): void
    {
        $this->seed(LibrarianSeeder::class);

        $ownerToken = $this->postJson('/api/login', [
            'phone'    => '0999999999',
            'password' => '123456',
        ])->assertOk()->json('data.token');

        $bookId = $this->withToken($ownerToken)->postJson('/api/owner/books', [
            'title'              => 'الأيام',
            'author'             => 'طه حسين',
            'category_name'      => 'السيرة والأدب',
            'category_icon_key'  => 'book',
            'available_quantity' => 4,
            'price'              => 10000,
        ])->assertCreated()->json('data.id');

        $reg = $this->postJson('/api/register', [
            'name'                  => 'سارة العلي',
            'phone'                 => '0944556677',
            'password'              => 'pass1234',
            'password_confirmation' => 'pass1234',
        ])->assertCreated();
        $borrowerToken = $reg->json('data.token');
        $reg->assertJsonPath('data.user.wallet_balance', '0.00');

        // 1. Customer submits top-up #1 (25,000 SYP)
        $topup1 = $this->asToken($borrowerToken)->postJson('/api/wallet/topup-requests', [
            'amount'             => 25000,
            'transfer_reference' => 'TR-990011',
            'notes'              => 'تحويل شام كاش',
        ], ['Accept-Language' => 'ar'])->assertCreated();

        $topup1Id = $topup1->json('data.id');
        $topup1->assertJsonPath('data.status', 'pending');

        // Owner sees pending top-up & approves it
        $ownerList = $this->asToken($ownerToken)
            ->getJson('/api/owner/wallet/topup-requests?status=pending')
            ->assertOk();
        $ownerList->assertJsonCount(1, 'data');
        $ownerList->assertJsonPath('meta.pending_count', 1);

        $this->asToken($ownerToken)
            ->postJson("/api/owner/wallet/topup-requests/{$topup1Id}/approve", [], ['Accept-Language' => 'ar'])
            ->assertOk()
            ->assertJsonPath('data.status', 'approved');

        // Double approval must fail with 422
        $this->asToken($ownerToken)
            ->postJson("/api/owner/wallet/topup-requests/{$topup1Id}/approve", [], ['Accept-Language' => 'ar'])
            ->assertUnprocessable();

        // 2. Customer submits top-up #2 -> Owner rejects WITH optional reason
        $topup2Id = $this->asToken($borrowerToken)->postJson('/api/wallet/topup-requests', [
            'amount'             => 50000,
            'transfer_reference' => 'TR-BAD-01',
        ])->assertCreated()->json('data.id');

        $this->asToken($ownerToken)
            ->postJson("/api/owner/wallet/topup-requests/{$topup2Id}/reject", [
                'reason' => 'رقم الحوالة غير مطابق للكشف',
            ], ['Accept-Language' => 'ar'])
            ->assertOk()
            ->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.rejection_reason', 'رقم الحوالة غير مطابق للكشف');

        // 3. Customer submits top-up #3 -> Owner rejects WITHOUT reason (optional)
        $topup3Id = $this->asToken($borrowerToken)->postJson('/api/wallet/topup-requests', [
            'amount'             => 15000,
            'transfer_reference' => 'TR-BAD-02',
        ])->assertCreated()->json('data.id');

        $this->asToken($ownerToken)
            ->postJson("/api/owner/wallet/topup-requests/{$topup3Id}/reject")
            ->assertOk()
            ->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.rejection_reason', null);

        // Wallet summary reflects 25,000 balance, 3 requests, and 1 topup transaction
        $wallet = $this->asToken($borrowerToken)->getJson('/api/wallet')->assertOk();
        $wallet->assertJsonPath('data.balance', '25000.00');
        $wallet->assertJsonCount(3, 'data.topup_requests');
        $wallet->assertJsonCount(1, 'data.transactions');

        // 4. Paying an order exceeding balance (3 * 10,000 = 30,000 > 25,000) fails with 422
        $this->asToken($borrowerToken)->postJson('/api/orders', [
            'location'       => 'دمشق',
            'payment_method' => 'wallet',
            'items'          => [[
                'book_id'     => $bookId,
                'quantity'    => 3,
                'return_date' => now()->addDays(5)->format('Y-m-d'),
            ]],
        ], ['Accept-Language' => 'ar'])->assertUnprocessable();

        // 5. Paying an order within balance (2 * 10,000 = 20,000) succeeds & auto-marks paid
        $walletOrder = $this->asToken($borrowerToken)->postJson('/api/orders', [
            'location'       => 'دمشق',
            'payment_method' => 'wallet',
            'items'          => [[
                'book_id'     => $bookId,
                'quantity'    => 2,
                'return_date' => now()->addDays(5)->format('Y-m-d'),
            ]],
        ])->assertCreated();

        $walletOrderId = $walletOrder->json('data.id');
        $walletOrder->assertJsonPath('data.payment_method', 'wallet');
        $walletOrder->assertJsonPath('data.payment_status', 'paid');

        $this->asToken($borrowerToken)
            ->getJson('/api/wallet')
            ->assertOk()
            ->assertJsonPath('data.balance', '5000.00');

        // 6. Cancelling while still 'preparing' automatically refunds 20,000 back to wallet
        $this->asToken($borrowerToken)
            ->postJson("/api/orders/{$walletOrderId}/cancel")
            ->assertOk();

        $afterRefund = $this->asToken($borrowerToken)->getJson('/api/wallet')->assertOk();
        $afterRefund->assertJsonPath('data.balance', '25000.00');
        $afterRefund->assertJsonCount(3, 'data.transactions'); // topup + order_payment + refund
    }

    public function test_return_reminders_trigger_only_after_owner_marks_received_and_deduplicate(): void
    {
        $this->seed(LibrarianSeeder::class);

        $ownerToken = $this->postJson('/api/login', [
            'phone'    => '0999999999',
            'password' => '123456',
        ])->assertOk()->json('data.token');

        $bookId = $this->asToken($ownerToken)->postJson('/api/owner/books', [
            'title'              => 'عزازيل',
            'author'             => 'يوسف زيدان',
            'category_name'      => 'روايات',
            'category_icon_key'  => 'feather',
            'available_quantity' => 3,
            'price'              => 12000,
        ])->assertCreated()->json('data.id');

        $borrowerToken = $this->postJson('/api/register', [
            'name'                  => 'طارق حسن',
            'phone'                 => '0933221100',
            'password'              => 'pass1234',
            'password_confirmation' => 'pass1234',
        ])->assertCreated()->json('data.token');

        // Create an order with return date tomorrow (1 day away)
        $orderId = $this->asToken($borrowerToken)->postJson('/api/orders', [
            'location'       => 'حلب',
            'payment_info'   => 'الدفع عند الاستلام',
            'payment_method' => 'cash_on_delivery',
            'items'          => [[
                'book_id'     => $bookId,
                'quantity'    => 1,
                'return_date' => now()->addDay()->format('Y-m-d'),
            ]],
        ])->assertCreated()->json('data.id');

        // While 'preparing' or 'sent', NO return_reminder notifications should be generated
        $this->asToken($borrowerToken)
            ->postJson('/api/notifications/check-deadlines')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->asToken($ownerToken)
            ->patchJson("/api/owner/orders/{$orderId}/status", ['status' => 'sent'])
            ->assertOk();

        $this->asToken($borrowerToken)
            ->postJson('/api/notifications/check-deadlines')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        // Once Owner marks order 'received', return_reminder is automatically generated
        $this->asToken($ownerToken)
            ->patchJson("/api/owner/orders/{$orderId}/status", ['status' => 'received'])
            ->assertOk();

        $deadlines = $this->asToken($borrowerToken)
            ->postJson('/api/notifications/check-deadlines')
            ->assertOk();
        $deadlines->assertJsonCount(1, 'data');
        $deadlines->assertJsonPath('data.0.type', 'return_reminder');
        $deadlines->assertJsonPath('data.0.remaining_days', 1);
        $deadlines->assertJsonPath('data.0.related_order_id', $orderId);

        // Calling check-deadlines again and running artisan command must NOT duplicate reminders
        $this->artisan('kitabi:send-return-reminders')->assertExitCode(0);

        $this->asToken($borrowerToken)
            ->postJson('/api/notifications/check-deadlines')
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function test_owner_can_reject_order_with_optional_reason_and_refund_wallet(): void
    {
        $this->seed(LibrarianSeeder::class);

        $ownerToken = $this->postJson('/api/login', [
            'phone'    => '0999999999',
            'password' => '123456',
        ])->assertOk()->json('data.token');

        $bookId = $this->asToken($ownerToken)->postJson('/api/owner/books', [
            'title'              => 'ثلاثية غرناطة',
            'author'             => 'رضوى عاشور',
            'category_name'      => 'روايات',
            'category_icon_key'  => 'book',
            'available_quantity' => 5,
            'price'              => 8000,
        ])->assertCreated()->json('data.id');

        $borrowerToken = $this->postJson('/api/register', [
            'name'                  => 'رامي يوسف',
            'phone'                 => '0966112233',
            'password'              => 'pass1234',
            'password_confirmation' => 'pass1234',
        ])->assertCreated()->json('data.token');

        // Top up 20,000 SYP and approve it
        $topupId = $this->asToken($borrowerToken)->postJson('/api/wallet/topup-requests', [
            'amount'             => 20000,
            'transfer_reference' => 'TR-ORD-REJ',
        ])->assertCreated()->json('data.id');

        $this->asToken($ownerToken)
            ->postJson("/api/owner/wallet/topup-requests/{$topupId}/approve")
            ->assertOk();

        // 1. Wallet-paid order rejected WITH reason -> balance automatically refunded!
        $walletOrderId = $this->asToken($borrowerToken)->postJson('/api/orders', [
            'location'       => 'دمشق - المالكي',
            'payment_method' => 'wallet',
            'items'          => [[
                'book_id'     => $bookId,
                'quantity'    => 2,
                'return_date' => now()->addDays(5)->format('Y-m-d'),
            ]],
        ])->assertCreated()->json('data.id');

        $this->asToken($borrowerToken)
            ->getJson('/api/wallet')
            ->assertOk()
            ->assertJsonPath('data.balance', '4000.00');

        $this->asToken($ownerToken)
            ->postJson("/api/owner/orders/{$walletOrderId}/reject", [
                'reason' => 'العنوان خارج نطاق التوصيل حالياً',
            ], ['Accept-Language' => 'ar'])
            ->assertOk()
            ->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.rejection_reason', 'العنوان خارج نطاق التوصيل حالياً')
            ->assertJsonPath('data.payment_status', 'unpaid');

        // Full 16,000 SYP refunded back to 20,000 SYP!
        $this->asToken($borrowerToken)
            ->getJson('/api/wallet')
            ->assertOk()
            ->assertJsonPath('data.balance', '20000.00');

        // Customer sees rejected order & rejection reason in /api/orders
        $this->asToken($borrowerToken)
            ->getJson('/api/orders')
            ->assertOk()
            ->assertJsonPath('data.0.status', 'rejected')
            ->assertJsonPath('data.0.rejection_reason', 'العنوان خارج نطاق التوصيل حالياً');

        // Double rejection fails with 422
        $this->asToken($ownerToken)
            ->postJson("/api/owner/orders/{$walletOrderId}/reject")
            ->assertUnprocessable();

        // 2. COD order rejected WITHOUT reason (optional)
        $codOrderId = $this->asToken($borrowerToken)->postJson('/api/orders', [
            'location'       => 'دمشق',
            'payment_method' => 'cash_on_delivery',
            'items'          => [[
                'book_id'     => $bookId,
                'quantity'    => 1,
                'return_date' => now()->addDays(4)->format('Y-m-d'),
            ]],
        ])->assertCreated()->json('data.id');

        $this->asToken($ownerToken)
            ->postJson("/api/owner/orders/{$codOrderId}/reject")
            ->assertOk()
            ->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.rejection_reason', null);
    }

    public function test_otp_security_hashing_resend_cooldown_and_bruteforce_lockout(): void
    {
        config(['app.debug' => true]);
        $deliveredCode = '';
        OtpService::$testDeliveryObserver = function (string $phone, string $purpose, string $code) use (&$deliveredCode): void {
            $deliveredCode = $code;
        };

        try {
            $res = $this->postJson('/api/register/send-otp', [
                'name'                  => 'سارة',
                'phone'                 => '0933445566',
                'password'              => 'secret123',
                'password_confirmation' => 'secret123',
            ], ['Accept-Language' => 'ar'])->assertOk();

            $res->assertJsonMissingPath('data.debug_otp');
            $this->assertMatchesRegularExpression('/^\d{6}$/', $deliveredCode);

            // Immediate resend within 60s cooldown MUST be blocked with HTTP 429
            $this->postJson('/api/register/send-otp', [
                'name'                  => 'سارة',
                'phone'                 => '0933445566',
                'password'              => 'secret123',
                'password_confirmation' => 'secret123',
            ], ['Accept-Language' => 'ar'])->assertStatus(429);

            // 4 wrong verification attempts -> 422, 5th wrong attempt -> 429 lockout
            $wrongCode = $deliveredCode === '000000' ? '111111' : '000000';
            for ($i = 1; $i <= 4; $i++) {
                $this->postJson('/api/register/verify-otp', [
                    'name'                  => 'سارة',
                    'phone'                 => '0933445566',
                    'password'              => 'secret123',
                    'password_confirmation' => 'secret123',
                    'otp'                   => $wrongCode,
                ], ['Accept-Language' => 'ar'])->assertUnprocessable();
            }

            $this->postJson('/api/register/verify-otp', [
                'name'                  => 'سارة',
                'phone'                 => '0933445566',
                'password'              => 'secret123',
                'password_confirmation' => 'secret123',
                'otp'                   => $wrongCode,
            ], ['Accept-Language' => 'ar'])->assertStatus(429);

            // Even the real code MUST fail after lockout (429)
            $this->postJson('/api/register/verify-otp', [
                'name'                  => 'سارة',
                'phone'                 => '0933445566',
                'password'              => 'secret123',
                'password_confirmation' => 'secret123',
                'otp'                   => $deliveredCode,
            ], ['Accept-Language' => 'ar'])->assertStatus(429);
        } finally {
            OtpService::$testDeliveryObserver = null;
        }
    }

    private function asToken(string $token): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($token);
    }
}
