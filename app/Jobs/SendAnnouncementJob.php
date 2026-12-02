<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Announcement;
use App\Models\User;
use App\Notifications\Auth\AnnouncementNotification;
use Illuminate\Bus\Batchable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/**
 * 1人分のお知らせのDB通知保存とメール送信を行う。
 *
 * 同じJobの再試行では通知IDを再利用し、
 * 保存済みのDB通知と配信件数を重複して追加しない。
 */
class SendAnnouncementJob implements ShouldQueue
{
    use Batchable, Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 4;

    public array $backoff = [10, 30, 60];

    /** 同じJobの再試行でも維持する通知ID。 */
    private string $notificationId;

    public function __construct(
        private Announcement $announcement,
        private User $user
    ) {
        $this->notificationId = (string) Str::uuid();
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        $notification = new AnnouncementNotification($this->announcement);
        $notification->id = $this->notificationId;
        DB::transaction(function () use ($notification) {
            $notificationExists = $this->user->notifications()
                ->where('id', $this->notificationId)
                ->exists();

            if (! $notificationExists) {
                Notification::sendNow($this->user, $notification, ['database']);

                $this->announcement->increment('dispatched_count');
            }
        });
        // メール失敗時もDB通知を残し、Jobの再試行ではメール送信を再度試みる。
        Notification::sendNow($this->user, $notification, ['mail']);
    }

    // 外部から呼び出す(testで使用)ために実装。
    public function getUser(): User
    {
        return $this->user;
    }
}
