<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * 本人の通知一覧・詳細表示と既読化を扱うWeb画面用Controller。
 *
 * 個別既読化後は通知の遷移先へ移動し、全件既読化後は通知一覧へ戻る。
 * ポップオーバー向けのJSON応答はAPI側Controllerが担当する。
 */
class NotificationController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();

        $tab = $request->query('tab', 'all');

        if (! in_array($tab, ['all', 'unread'], true)) {
            $tab = 'all';
        }

        $query = $user->notifications()
            ->latest();

        if ($tab === 'unread') {
            $query->whereNull('read_at');
        }

        $notifications = $query
            ->paginate(10)
            ->withQueryString();

        $unreadCount = $user
            ->unreadNotifications()
            ->count();

        return view('notifications.index', [
            'notifications' => $notifications,
            'unreadCount' => $unreadCount,
            'tab' => $tab,
        ]);
    }

    public function markAsRead(Request $request, string $notification): RedirectResponse
    {
        $databaseNotification = $request->user()
            ->notifications()
            ->findOrFail($notification);

        $databaseNotification->markAsRead();

        $url = $databaseNotification->data['url']
            ?? route('notifications.index');

        return redirect()->to($url);
    }

    public function show(Request $request, string $notification): View
    {
        $databaseNotification = $request->user()
            ->notifications()
            ->findOrFail($notification);

        $databaseNotification->markAsRead();

        return view('notifications.show', [
            'notification' => $databaseNotification,
        ]);
    }

    public function markAllAsRead(Request $request): RedirectResponse
    {
        $request->user()
            ->unreadNotifications()
            ->update([
                'read_at' => now(),
            ]);

        return redirect()
            ->route('notifications.index');
    }
}
