<?php

namespace App\Notifications;

use App\Models\OrderItem;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

class ReturnReminderNotification extends Notification
{
    use Queueable;

    public function __construct(public OrderItem $item, public int $daysRemaining) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        $msg = $this->daysRemaining === 0
            ? "اليوم هو موعد إرجاع كتاب ({$this->item->book->title})."
            : "متبقي {$this->daysRemaining} يوم/أيام لإرجاع كتاب ({$this->item->book->title}).";

        return [
            'type'           => 'return_reminder',
            'title'          => 'تذكير بموعد إرجاع كتاب',
            'body'           => $msg,
            'order_id'       => $this->item->order_id,
            'book_id'        => $this->item->book_id,
            'return_date'    => $this->item->return_date->toDateString(),
            'days_remaining' => $this->daysRemaining,
        ];
    }
}
