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

class SendAnnouncementJob implements ShouldQueue
{
    use Batchable, Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 4;

    public array $backoff = [10, 30, 60];

    /**
     * Create a new job instance.
     */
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

        Notification::sendNow($this->user, $notification, ['mail']);
    }

    // 外部から呼び出す(testで使用)ために実装。
    public function getUser(): User
    {
        return $this->user;
    }
}
