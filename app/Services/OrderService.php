<?php

namespace App\Services;

use App\Models\Book;
use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OrderService
{
    public function createOrder(User $user, array $data): Order
    {
        return DB::transaction(function () use ($user, $data) {
            $location = $data['location'] ?? $data['location_details'] ?? $user->location_details ?? '';

            $order = Order::create([
                'user_id'          => $user->id,
                'location_details' => $location,
                'payment_info'     => $data['payment_info'] ?? ($user->payment_info ?? ''),
                'status'           => 'preparing',
                'payment_status'   => 'unpaid',
                'stock_deducted'   => false,
            ]);

            $order->order_number = 'KTB-' . (1000 + $order->id);
            $order->save();

            foreach ($data['items'] as $item) {
                $book = Book::lockForUpdate()->findOrFail($item['book_id']);

                if ($book->stock_quantity < $item['quantity']) {
                    throw ValidationException::withMessages([
                        'items' => ["Insufficient stock for book ({$book->title}). Available: {$book->stock_quantity}"],
                    ]);
                }

                $order->items()->create([
                    'book_id'     => $book->id,
                    'quantity'    => $item['quantity'],
                    'return_date' => $item['return_date'],
                    'unit_price'  => $book->price,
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
                        $bookTitle = $firstItem?->book?->title ?? 'Books';

                        return [
                            'target_role'      => 'owner',
                            'type'             => 'new_order',
                            'title_ar'         => "ط·آ·ط¸â€‍ط·آ¨ ط·آ§ط·آ³ط·ع¾ط·آ¹ط·آ§ط·آ±ط·آ© ط·آ¬ط·آ¯ط¸ظ¹ط·آ¯ #{$this->order->order_number}",
                            'title_en'         => "New Borrow Order #{$this->order->order_number}",
                            'body_ar'          => "ط¸â€ڑط·آ§ط¸â€¦ {$this->order->user?->name} ط·آ¨ط·آ¥ط¸â€ ط·آ´ط·آ§ط·طŒ ط·آ·ط¸â€‍ط·آ¨ ط·آ¬ط·آ¯ط¸ظ¹ط·آ¯ ({$bookTitle}).",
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
                $lockedOrder->user->notify(new class($lockedOrder) extends \Illuminate\Notifications\Notification {
                    public function __construct(public Order $order) {}

                    public function via(object $notifiable): array
                    {
                        return ['database'];
                    }

                    public function toArray(object $notifiable): array
                    {
                        return [
                            'target_role'      => 'borrower',
                            'type'             => 'order_status_changed',
                            'title_ar'         => "ط·ع¾ط·آ­ط·آ¯ط¸ظ¹ط·آ« ط·آ­ط·آ§ط¸â€‍ط·آ© ط·آ§ط¸â€‍ط·آ·ط¸â€‍ط·آ¨ #{$this->order->order_number}",
                            'title_en'         => "Order #{$this->order->order_number} Status Updated",
                            'body_ar'          => "ط·آ£ط·آµط·آ¨ط·آ­ط·ع¾ ط·آ­ط·آ§ط¸â€‍ط·آ© ط·آ§ط¸â€‍ط·آ·ط¸â€‍ط·آ¨ #{$this->order->order_number}: {$this->order->status}.",
                            'body_en'          => "Order #{$this->order->order_number} status is now {$this->order->status}.",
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

    public function updateStatusByBorrower(Order $order, string $newStatus): Order
    {
        return DB::transaction(function () use ($order, $newStatus) {
            $lockedOrder = Order::with(['items.book', 'user'])->lockForUpdate()->findOrFail($order->id);
            $previousStatus = $lockedOrder->status;

            $lockedOrder->status = $newStatus;
            $lockedOrder->save();

            if ($previousStatus !== $newStatus) {
                $owners = User::where('role', 'owner')->get();
                foreach ($owners as $owner) {
                    $owner->notify(new class($lockedOrder) extends \Illuminate\Notifications\Notification {
                        public function __construct(public Order $order) {}

                        public function via(object $notifiable): array
                        {
                            return ['database'];
                        }

                        public function toArray(object $notifiable): array
                        {
                            return [
                                'target_role'      => 'owner',
                                'type'             => 'order_status_changed',
                                'title_ar'         => "ط·ع¾ط·آ­ط·آ¯ط¸ظ¹ط·آ« ط·آ­ط·آ§ط¸â€‍ط·آ© ط·آ§ط¸â€‍ط·آ·ط¸â€‍ط·آ¨ #{$this->order->order_number}",
                                'title_en'         => "Order #{$this->order->order_number} Status Updated",
                                'body_ar'          => "ط·ع¾ط¸â€¦ ط·ع¾ط·آ­ط·آ¯ط¸ظ¹ط·آ« ط·آ­ط·آ§ط¸â€‍ط·آ© ط·آ§ط¸â€‍ط·آ·ط¸â€‍ط·آ¨ #{$this->order->order_number} ط·آ¥ط¸â€‍ط¸â€° {$this->order->status}.",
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
}