<?php

namespace App\Services;

use App\Models\Order;
use App\Models\User;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;

class ReturnReminderService
{
    /**
     * Maximum days remaining (inclusive) before triggering a return reminder notification.
     * Covers: 2 days left, 1 day left, due today (0), and overdue (< 0).
     */
    private const REMINDER_THRESHOLD_DAYS = 2;

    /**
     * Scans all `received` orders for a single borrower and generates
     * deduplicated daily database return-reminder notifications.
     *
     * @return array<int, DatabaseNotification>
     */
    public function syncForBorrower(User $borrower): array
    {
        if ($borrower->isOwner()) {
            return [];
        }

        $orders = Order::with('items.book')
            ->where('user_id', $borrower->id)
            ->where('status', 'received')
            ->get();

        if ($orders->isEmpty()) {
            return [];
        }

        $today = Carbon::today();
        $todayExisting = $borrower->notifications()
            ->whereDate('created_at', $today->toDateString())
            ->get();

        $existingKeys = [];
        foreach ($todayExisting as $existing) {
            $data = is_array($existing->data) ? $existing->data : [];
            if (($data['type'] ?? null) !== 'return_reminder') {
                continue;
            }
            $key = sprintf(
                '%d:%d:%d',
                (int) ($data['related_order_id'] ?? 0),
                (int) ($data['book_id'] ?? 0),
                (int) ($data['remaining_days'] ?? 99999)
            );
            $existingKeys[$key] = true;
        }

        $createdIds = [];

        foreach ($orders as $order) {
            $orderNumber = $order->order_number ?? ('KTB-' . (1000 + $order->id));

            foreach ($order->items as $item) {
                if (! $item->return_date) {
                    continue;
                }

                $returnDay = Carbon::parse($item->return_date)->startOfDay();
                $daysRemaining = (int) $today->diffInDays($returnDay, false);

                if ($daysRemaining > self::REMINDER_THRESHOLD_DAYS) {
                    continue;
                }

                $dedupKey = sprintf('%d:%d:%d', $order->id, (int) $item->book_id, $daysRemaining);
                if (isset($existingKeys[$dedupKey])) {
                    continue;
                }

                $bookTitle = $item->book?->title ?? 'الكتاب';
                $bookTitleEn = $item->book?->title ?? 'Book';
                $dueDateFormatted = $returnDay->format('Y-m-d');

                [$titleAr, $bodyAr, $titleEn, $bodyEn] = $this->buildReminderCopy(
                    $daysRemaining,
                    $bookTitle,
                    $bookTitleEn,
                    $orderNumber,
                    $dueDateFormatted
                );

                $payload = [
                    'target_role'      => 'borrower',
                    'type'             => 'return_reminder',
                    'title_ar'         => $titleAr,
                    'title_en'         => $titleEn,
                    'body_ar'          => $bodyAr,
                    'body_en'          => $bodyEn,
                    'related_order_id' => $order->id,
                    'book_id'          => (int) $item->book_id,
                    'remaining_days'   => $daysRemaining,
                    'is_read'          => false,
                ];

                $borrower->notify(new class($payload) extends Notification {
                    public function __construct(public array $payload) {}

                    public function via(object $notifiable): array
                    {
                        return ['database'];
                    }

                    public function toArray(object $notifiable): array
                    {
                        return $this->payload;
                    }
                });

                $existingKeys[$dedupKey] = true;
                $latest = $borrower->notifications()->latest()->first();
                if ($latest) {
                    $createdIds[] = $latest->id;
                }
            }
        }

        if (empty($createdIds)) {
            return [];
        }

        return $borrower->notifications()
            ->whereIn('id', $createdIds)
            ->latest()
            ->get()
            ->all();
    }

    /**
     * Scans all borrowers with `received` orders and dispatches pending reminders.
     */
    public function syncAll(): int
    {
        $borrowerIds = Order::where('status', 'received')
            ->distinct()
            ->pluck('user_id');

        $count = 0;
        foreach (User::whereIn('id', $borrowerIds)->get() as $borrower) {
            $count += count($this->syncForBorrower($borrower));
        }

        return $count;
    }

    /**
     * @return array{0: string, 1: string, 2: string, 3: string}
     */
    private function buildReminderCopy(
        int $daysRemaining,
        string $bookTitleAr,
        string $bookTitleEn,
        string $orderNumber,
        string $dueDate
    ): array {
        if ($daysRemaining < 0) {
            $overdueDays = abs($daysRemaining);
            return [
                'تنبيه: تأخر موعد إرجاع كتاب',
                "تأخر موعد إرجاع كتاب «{$bookTitleAr}» (الطلب #{$orderNumber}) بمقدار {$overdueDays} يوم (كان الموعد {$dueDate}). يرجى إرجاعه للمكتبة بأقرب وقت.",
                'Overdue Book Return',
                "«{$bookTitleEn}» (Order #{$orderNumber}) is {$overdueDays} day(s) overdue (due {$dueDate}). Please return it to the library promptly.",
            ];
        }

        if ($daysRemaining === 0) {
            return [
                'اليوم موعد إرجاع الكتاب',
                "اليوم ({$dueDate}) هو موعد إرجاع كتاب «{$bookTitleAr}» (الطلب #{$orderNumber}). يرجى تسليمه للمكتبة.",
                'Book Return Due Today',
                "«{$bookTitleEn}» (Order #{$orderNumber}) is due back today ({$dueDate}). Please return it to the library.",
            ];
        }

        if ($daysRemaining === 1) {
            return [
                'تذكير بإرجاع كتاب غداً',
                "تبقّى يوم واحد فقط على موعد إرجاع كتاب «{$bookTitleAr}» (الطلب #{$orderNumber} • الموعد {$dueDate}).",
                'Return Reminder: Due Tomorrow',
                "Only 1 day remains to return «{$bookTitleEn}» (Order #{$orderNumber} • due {$dueDate}).",
            ];
        }

        return [
            "تذكير بإرجاع كتاب خلال {$daysRemaining} أيام",
            "تبقّى {$daysRemaining} أيام على موعد إرجاع كتاب «{$bookTitleAr}» (الطلب #{$orderNumber} • الموعد {$dueDate}).",
            "Return Reminder: {$daysRemaining} Days Left",
            "{$daysRemaining} days remain to return «{$bookTitleEn}» (Order #{$orderNumber} • due {$dueDate}).",
        ];
    }
}
