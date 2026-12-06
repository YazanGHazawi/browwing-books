<?php

namespace App\Notifications;

use App\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

class NewOrderNotification extends Notification
{
    use Queueable;

    public function __construct(public Order $order) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'type'     => 'new_order',
            'title'    => 'طلب استعارة جديد',
            'body'     => "تم استلام طلب استعارة جديد رقم #{$this->order->id} من {$this->order->user->name}",
            'order_id' => $this->order->id,
        ];
    }
}
