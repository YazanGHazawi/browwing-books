<?php

namespace App\Services;

use App\Models\Book;
use App\Models\Order;
use App\Models\User;
use App\Models\WalletTransaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OrderService
{
    public function __construct(
        protected ReturnReminderService $returnReminderService
    ) {}

    public function createOrder(User $user, array $data): Order
    {
        return DB::transaction(function () use ($user, $data) {
            $location = $data['location'] ?? $data['location_details'] ?? $user->location_details ?? '';
            $paymentMethod = $data['payment_method'] ?? 'cash_on_delivery';
            if ($paymentMethod === 'sham_cash') {
                $paymentMethod = 'electronic_sham_cash';
            }

            $transactionReference = isset($data['transaction_reference'])
                ? trim((string) $data['transaction_reference'])
                : null;
            if ($transactionReference === '') {
                $transactionReference = null;
            }

            $lockedItems = [];
            $orderTotal = 0.0;

            foreach ($data['items'] as $item) {
                $book = Book::lockForUpdate()->findOrFail($item['book_id']);

                if ($book->stock_quantity < $item['quantity']) {
                    throw ValidationException::withMessages([
                        'items' => ["Insufficient stock for book ({$book->title}). Available: {$book->stock_quantity}"],
                    ]);
                }

                $unitPrice = (float) $book->price;
                $orderTotal += $unitPrice * (int) $item['quantity'];

                $lockedItems[] = [
                    'book'        => $book,
                    'quantity'    => (int) $item['quantity'],
                    'return_date' => $item['return_date'],
                    'unit_price'  => $unitPrice,
                ];
            }

            $orderTotal = round($orderTotal, 2);
            $paymentStatus = 'unpaid';
            $lockedCustomer = null;
            $newWalletBalance = null;

            if ($paymentMethod === 'wallet') {
                $lockedCustomer = User::lockForUpdate()->findOrFail($user->id);
                $currentBalance = (float) ($lockedCustomer->wallet_balance ?? 0);

                if ($currentBalance + 0.0001 < $orderTotal) {
                    $msg = app()->getLocale() === 'ar'
                        ? 'رصيد محفظتك غير كافٍ لإتمام هذا الطلب. يرجى شحن المحفظة أولاً.'
                        : 'Insufficient wallet balance to complete this order. Please top up your wallet first.';
                    throw ValidationException::withMessages([
                        'payment_method' => [$msg],
                    ]);
                }

                $newWalletBalance = round($currentBalance - $orderTotal, 2);
                $lockedCustomer->wallet_balance = $newWalletBalance;
                $lockedCustomer->save();
                $paymentStatus = 'paid';
            }

            $defaultPaymentInfo = $paymentMethod === 'wallet'
                ? 'الدفع من المحفظة'
                : ($user->payment_info ?? '');

            $order = Order::create([
                'user_id'               => $user->id,
                'location_details'      => $location,
                'payment_info'          => ($data['payment_info'] ?? '') !== '' ? $data['payment_info'] : $defaultPaymentInfo,
                'payment_method'        => $paymentMethod,
                'transaction_reference' => $transactionReference,
                'status'                => 'preparing',
                'payment_status'        => $paymentStatus,
                'stock_deducted'        => false,
            ]);

            $order->order_number = 'KTB-' . (1000 + $order->id);
            $order->save();

            foreach ($lockedItems as $entry) {
                $order->items()->create([
                    'book_id'     => $entry['book']->id,
                    'quantity'    => $entry['quantity'],
                    'return_date' => $entry['return_date'],
                    'unit_price'  => $entry['unit_price'],
                ]);
            }

            if ($paymentMethod === 'wallet' && $lockedCustomer !== null && $orderTotal > 0) {
                WalletTransaction::create([
                    'user_id'        => $lockedCustomer->id,
                    'type'           => WalletTransaction::TYPE_ORDER_PAYMENT,
                    'amount'         => $orderTotal,
                    'balance_after'  => $newWalletBalance ?? 0,
                    'description_ar' => "دفع طلب الاستعارة #{$order->order_number}",
                    'description_en' => "Payment for borrow order #{$order->order_number}",
                    'reference'      => $order->order_number,
                ]);
            }

            $order->load(['items.book.category', 'user']);

            $owners = User::where('role', 'owner')->get();
            foreach ($owners as $owner) {
                $owner->notify(new class($order) extends \Illuminate\Notifications\Notification {
                    public function __construct(public Order $order) {}

                    public function via(object $notifiable): array
                    {
                        return ['database'];
                    }

                    public function toArray(object $notifiable): array
                    {
                        $firstItem = $this->order->items->first();
                        $bookTitle = $firstItem?->book?->title ?? 'الكتب';

                        return [
                            'target_role'      => 'owner',
                            'type'             => 'new_order',
                            'title_ar'         => "طلب استعارة جديد #{$this->order->order_number}",
                            'title_en'         => "New Borrow Order #{$this->order->order_number}",
                            'body_ar'          => "قام {$this->order->user?->name} بإنشاء طلب استعارة جديد ({$bookTitle}).",
                            'body_en'          => "{$this->order->user?->name} created a new order ({$bookTitle}).",
                            'related_order_id' => $this->order->id,
                            'remaining_days'   => null,
                            'is_read'          => false,
                        ];
                    }
                });
            }

            return $order;
        });
    }

    public function updateStatusByOwner(Order $order, string $newStatus): Order
    {
        return DB::transaction(function () use ($order, $newStatus) {
            $lockedOrder = Order::with(['items.book', 'user'])->lockForUpdate()->findOrFail($order->id);
            $previousStatus = $lockedOrder->status;

            if ($lockedOrder->status === 'rejected') {
                $msg = app()->getLocale() === 'ar'
                    ? 'لا يمكن تعديل حالة طلب مرفوض.'
                    : 'Cannot change the status of a rejected order.';
                throw ValidationException::withMessages(['status' => [$msg]]);
            }

            if ($newStatus === 'sent' && ! $lockedOrder->stock_deducted) {
                foreach ($lockedOrder->items as $item) {
                    $book = Book::lockForUpdate()->findOrFail($item->book_id);

                    if ($book->stock_quantity < $item->quantity) {
                        throw ValidationException::withMessages([
                            'status' => ["Insufficient stock for book ({$book->title}). Available: {$book->stock_quantity}"],
                        ]);
                    }
                }

                foreach ($lockedOrder->items as $item) {
                    $book = Book::lockForUpdate()->findOrFail($item->book_id);
                    $book->decrement('stock_quantity', $item->quantity);
                }

                $lockedOrder->stock_deducted = true;
            }

            $lockedOrder->status = $newStatus;
            $lockedOrder->save();

            if ($previousStatus !== $newStatus && $lockedOrder->user) {
                $statusAr = $this->statusLabelAr($lockedOrder->status);
                $nearestReturn = $lockedOrder->items
                    ->filter(fn ($i) => $i->return_date !== null)
                    ->sortBy('return_date')
                    ->first()?->return_date?->format('Y-m-d');

                $lockedOrder->user->notify(new class($lockedOrder, $statusAr, $nearestReturn) extends \Illuminate\Notifications\Notification {
                    public function __construct(
                        public Order $order,
                        public string $statusAr,
                        public ?string $nearestReturn
                    ) {}

                    public function via(object $notifiable): array
                    {
                        return ['database'];
                    }

                    public function toArray(object $notifiable): array
                    {
                        if ($this->order->status === 'received') {
                            $dateHintAr = $this->nearestReturn ? " (أقرب موعد إرجاع: {$this->nearestReturn})" : '';
                            $dateHintEn = $this->nearestReturn ? " (nearest return date: {$this->nearestReturn})" : '';
                            return [
                                'target_role'      => 'borrower',
                                'type'             => 'order_status_changed',
                                'title_ar'         => "تم تأكيد استلام الطلب #{$this->order->order_number}",
                                'title_en'         => "Order #{$this->order->order_number} Marked Received",
                                'body_ar'          => "بدأ عداد الوقت المتبقي لإرجاع كتب الطلب #{$this->order->order_number}{$dateHintAr}.",
                                'body_en'          => "Your return countdown for order #{$this->order->order_number} has started{$dateHintEn}.",
                                'related_order_id' => $this->order->id,
                                'remaining_days'   => null,
                                'is_read'          => false,
                            ];
                        }

                        return [
                            'target_role'      => 'borrower',
                            'type'             => 'order_status_changed',
                            'title_ar'         => "تحديث حالة الطلب #{$this->order->order_number}",
                            'title_en'         => "Order #{$this->order->order_number} Status Updated",
                            'body_ar'          => "أصبحت حالة الطلب #{$this->order->order_number}: {$this->statusAr}.",
                            'body_en'          => "Order #{$this->order->order_number} status is now {$this->order->status}.",
                            'related_order_id' => $this->order->id,
                            'remaining_days'   => null,
                            'is_read'          => false,
                        ];
                    }
                });
            }

            if ($newStatus === 'received' && $lockedOrder->user) {
                $this->returnReminderService->syncForBorrower($lockedOrder->user);
            }

            return $lockedOrder->fresh(['items.book.category', 'user']);
        });
    }

    public function updateStatusByBorrower(Order $order, string $newStatus): Order
    {
        return DB::transaction(function () use ($order, $newStatus) {
            $lockedOrder = Order::with(['items.book', 'user'])->lockForUpdate()->findOrFail($order->id);
            $previousStatus = $lockedOrder->status;

            if ($lockedOrder->status === 'rejected') {
                $msg = app()->getLocale() === 'ar'
                    ? 'لا يمكن تعديل حالة طلب مرفوض.'
                    : 'Cannot change the status of a rejected order.';
                throw ValidationException::withMessages(['status' => [$msg]]);
            }

            $lockedOrder->status = $newStatus;
            $lockedOrder->save();

            if ($previousStatus !== $newStatus) {
                $statusAr = $this->statusLabelAr($lockedOrder->status);
                $owners = User::where('role', 'owner')->get();
                foreach ($owners as $owner) {
                    $owner->notify(new class($lockedOrder, $statusAr) extends \Illuminate\Notifications\Notification {
                        public function __construct(
                            public Order $order,
                            public string $statusAr
                        ) {}

                        public function via(object $notifiable): array
                        {
                            return ['database'];
                        }

                        public function toArray(object $notifiable): array
                        {
                            return [
                                'target_role'      => 'owner',
                                'type'             => 'order_status_changed',
                                'title_ar'         => "تحديث حالة الطلب #{$this->order->order_number}",
                                'title_en'         => "Order #{$this->order->order_number} Status Updated",
                                'body_ar'          => "تم تحديث حالة الطلب #{$this->order->order_number} إلى {$this->statusAr}.",
                                'body_en'          => "Order #{$this->order->order_number} status changed to {$this->order->status}.",
                                'related_order_id' => $this->order->id,
                                'remaining_days'   => null,
                                'is_read'          => false,
                            ];
                        }
                    });
                }
            }

            return $lockedOrder->fresh(['items.book.category', 'user']);
        });
    }

    public function updatePaymentStatus(Order $order, string $paymentStatus): Order
    {
        return DB::transaction(function () use ($order, $paymentStatus) {
            $lockedOrder = Order::with(['items.book', 'user'])->lockForUpdate()->findOrFail($order->id);
            $lockedOrder->payment_status = $paymentStatus;
            $lockedOrder->save();

            return $lockedOrder->fresh(['items.book.category', 'user']);
        });
    }

    public function cancelOrderByBorrower(User $user, Order $order): void
    {
        DB::transaction(function () use ($user, $order) {
            $lockedOrder = Order::with(['items.book', 'user'])
                ->lockForUpdate()
                ->findOrFail($order->id);

            if ($lockedOrder->status !== 'preparing' || $lockedOrder->stock_deducted) {
                $msg = app()->getLocale() === 'ar'
                    ? 'لا يمكن إلغاء الطلب بعد موافقة صاحب المكتبة عليه.'
                    : 'Cannot cancel an order after the library owner has approved it.';
                throw ValidationException::withMessages(['status' => [$msg]]);
            }

            $orderNumber = $lockedOrder->order_number ?? ('KTB-' . (1000 + $lockedOrder->id));
            $borrowerName = $user->name;

            if ($lockedOrder->payment_method === 'wallet' && $lockedOrder->payment_status === 'paid') {
                $refundTotal = round(
                    (float) $lockedOrder->items->sum(
                        fn ($item) => (float) $item->unit_price * (int) $item->quantity
                    ),
                    2
                );

                if ($refundTotal > 0) {
                    $lockedCustomer = User::lockForUpdate()->findOrFail($lockedOrder->user_id);
                    $newBalance = round((float) ($lockedCustomer->wallet_balance ?? 0) + $refundTotal, 2);
                    $lockedCustomer->wallet_balance = $newBalance;
                    $lockedCustomer->save();

                    WalletTransaction::create([
                        'user_id'        => $lockedCustomer->id,
                        'type'           => WalletTransaction::TYPE_REFUND,
                        'amount'         => $refundTotal,
                        'balance_after'  => $newBalance,
                        'description_ar' => "استرداد قيمة الطلب الملغى #{$orderNumber}",
                        'description_en' => "Refund for cancelled order #{$orderNumber}",
                        'reference'      => $orderNumber,
                    ]);
                }
            }

            $lockedOrder->items()->delete();
            $lockedOrder->delete();

            $owners = User::where('role', 'owner')->get();
            foreach ($owners as $owner) {
                $owner->notify(new class($orderNumber, $borrowerName) extends \Illuminate\Notifications\Notification {
                    public function __construct(
                        public string $orderNumber,
                        public string $borrowerName
                    ) {}

                    public function via(object $notifiable): array
                    {
                        return ['database'];
                    }

                    public function toArray(object $notifiable): array
                    {
                        return [
                            'target_role'      => 'owner',
                            'type'             => 'order_status_changed',
                            'title_ar'         => "إلغاء طلب استعارة #{$this->orderNumber}",
                            'title_en'         => "Borrow Order #{$this->orderNumber} Cancelled",
                            'body_ar'          => "قام {$this->borrowerName} بإلغاء الطلب #{$this->orderNumber} قبل الموافقة عليه.",
                            'body_en'          => "{$this->borrowerName} cancelled order #{$this->orderNumber} prior to approval.",
                            'related_order_id' => null,
                            'remaining_days'   => null,
                            'is_read'          => false,
                        ];
                    }
                });
            }
        });
    }

    public function rejectOrderByOwner(Order $order, ?string $reason = null): Order
    {
        $cleanReason = is_string($reason) ? trim($reason) : null;
        if ($cleanReason === '') {
            $cleanReason = null;
        }

        return DB::transaction(function () use ($order, $cleanReason) {
            $lockedOrder = Order::with(['items.book', 'user'])
                ->lockForUpdate()
                ->findOrFail($order->id);

            if (in_array($lockedOrder->status, ['received', 'rejected'], true)) {
                $msg = app()->getLocale() === 'ar'
                    ? 'لا يمكن رفض هذا الطلب بعد تسليمه أو رفضه مسبقاً.'
                    : 'This order can no longer be rejected.';
                throw ValidationException::withMessages(['status' => [$msg]]);
            }

            if ($lockedOrder->stock_deducted) {
                foreach ($lockedOrder->items as $item) {
                    $book = Book::lockForUpdate()->find($item->book_id);
                    if ($book) {
                        $book->increment('stock_quantity', (int) $item->quantity);
                    }
                }
                $lockedOrder->stock_deducted = false;
            }

            $orderNumber = $lockedOrder->order_number ?? ('KTB-' . (1000 + $lockedOrder->id));

            if ($lockedOrder->payment_method === 'wallet' && $lockedOrder->payment_status === 'paid') {
                $refundTotal = round(
                    (float) $lockedOrder->items->sum(
                        fn ($item) => (float) $item->unit_price * (int) $item->quantity
                    ),
                    2
                );

                if ($refundTotal > 0) {
                    $lockedCustomer = User::lockForUpdate()->findOrFail($lockedOrder->user_id);
                    $newBalance = round((float) ($lockedCustomer->wallet_balance ?? 0) + $refundTotal, 2);
                    $lockedCustomer->wallet_balance = $newBalance;
                    $lockedCustomer->save();

                    WalletTransaction::create([
                        'user_id'        => $lockedCustomer->id,
                        'type'           => WalletTransaction::TYPE_REFUND,
                        'amount'         => $refundTotal,
                        'balance_after'  => $newBalance,
                        'description_ar' => "استرداد قيمة الطلب المرفوض #{$orderNumber}",
                        'description_en' => "Refund for rejected order #{$orderNumber}",
                        'reference'      => $orderNumber,
                    ]);
                }

                $lockedOrder->payment_status = 'unpaid';
            }

            $lockedOrder->status = 'rejected';
            $lockedOrder->rejection_reason = $cleanReason;
            $lockedOrder->save();

            if ($lockedOrder->user) {
                $lockedOrder->user->notify(new class($lockedOrder, $cleanReason) extends \Illuminate\Notifications\Notification {
                    public function __construct(
                        public Order $order,
                        public ?string $reason
                    ) {}

                    public function via(object $notifiable): array
                    {
                        return ['database'];
                    }

                    public function toArray(object $notifiable): array
                    {
                        $bodyAr = "تم رفض طلب الاستعارة #{$this->order->order_number} من قِبل صاحب المكتبة.";
                        $bodyEn = "Your borrow order #{$this->order->order_number} was rejected by the library owner.";
                        if ($this->reason !== null) {
                            $bodyAr .= " السبب: {$this->reason}";
                            $bodyEn .= " Reason: {$this->reason}";
                        }

                        return [
                            'target_role'      => 'borrower',
                            'type'             => 'order_status_changed',
                            'title_ar'         => "تم رفض الطلب #{$this->order->order_number}",
                            'title_en'         => "Order #{$this->order->order_number} Rejected",
                            'body_ar'          => $bodyAr,
                            'body_en'          => $bodyEn,
                            'related_order_id' => $this->order->id,
                            'remaining_days'   => null,
                            'is_read'          => false,
                        ];
                    }
                });
            }

            return $lockedOrder->fresh(['items.book.category', 'user']);
        });
    }

    private function statusLabelAr(string $status): string
    {
        return match ($status) {
            'preparing' => 'قيد التجهيز',
            'sent'      => 'تم الإرسال',
            'received'  => 'تم الاستلام',
            'rejected'  => 'مرفوض',
            default     => $status,
        };
    }
}
