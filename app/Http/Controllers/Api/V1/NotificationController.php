<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\NotificationResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

class NotificationController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $user = $request->user();

        $notifications = $user->notifications()
            ->limit(10)
            ->get();

        $unreadNotifications = $user->unreadNotifications()
            ->limit(10)
            ->get();

        $unreadCount = $user->unreadNotifications()->count();

        return NotificationResource::collection($notifications)
            ->additional([
                'unread_notifications' => NotificationResource::collection($unreadNotifications)
                    ->resolve($request),
                'unread_count' => $unreadCount,
            ]);
    }

    public function markAsRead(Request $request, string $notification): JsonResponse
    {
        $user = $request->user();

        $databaseNotification = $user->notifications()->findOrFail($notification);

        $databaseNotification->markAsRead();

        return response()->json([
            'url' => $databaseNotification->data['url'] ?? route('notifications.index'),
        ]);
    }

    public function readAll(Request $request): Response
    {
        $user = $request->user();
        $databaseNotifications = $user
            ->notifications()
            ->where('read_at', null)
            ->update([
                'read_at' => now(),
            ]);

        return response()->noContent();
    }
}
