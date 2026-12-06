<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;

class NotificationController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();

        $items = $user->notifications()->latest()->get()->map(function (DatabaseNotification $n) use ($user) {
            return $this->formatNotification($n, $user->role);
        });

        return response()->json([
            'data' => $items,
        ]);
    }

    public function markAsRead(Request $request, string $id)
    {
        $user = $request->user();
        $notification = $user->notifications()->findOrFail($id);
        $notification->markAsRead();

        return response()->json([
            'data' => $this->formatNotification($notification->fresh(), $user->role),
        ]);
    }

    public function markAllAsRead(Request $request)
    {
        $request->user()->unreadNotifications->markAsRead();

        return response()->json([
            'message' => 'All notifications marked as read.',
        ]);
    }

    private function formatNotification(DatabaseNotification $n, string $defaultRole): array
    {
        $data = is_array($n->data) ? $n->data : [];

        return [
            'id'               => $n->id,
            'target_role'      => $data['target_role'] ?? $defaultRole,
            'type'             => $data['type'] ?? 'order_status_changed',
            'title_ar'         => $data['title_ar'] ?? ($data['title'] ?? ''),
            'title_en'         => $data['title_en'] ?? ($data['title'] ?? ''),
            'body_ar'          => $data['body_ar'] ?? ($data['body'] ?? ''),
            'body_en'          => $data['body_en'] ?? ($data['body'] ?? ''),
            'related_order_id' => $data['related_order_id'] ?? ($data['order_id'] ?? null),
            'remaining_days'   => $data['remaining_days'] ?? null,
            'is_read'          => $n->read_at !== null,
            'created_at'       => optional($n->created_at)->toIso8601ZuluString(),
        ];
    }
}