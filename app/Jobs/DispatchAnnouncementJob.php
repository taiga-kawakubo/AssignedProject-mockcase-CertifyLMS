<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\AnnouncementTargetType;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Announcement;
use App\Models\User;
use Illuminate\Bus\Batch;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Bus;


/**
 * お知らせの配信対象者を取得し、受信者ごとの送信Jobをバッチへ登録する。
 * 一部のJobが失敗しても他の配信を継続する。
 */
class DispatchAnnouncementJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Create a new job instance.
     */
    public function __construct(
        private Announcement $announcement,
    ) {}

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        $recipients = $this->recipientsFor($this->announcement);

        $announcementId = $this->announcement->id;

        $jobs = [];

        foreach ($recipients as $recipient) {
            $sendAnnouncementJob = new SendAnnouncementJob($this->announcement, $recipient);
            $jobs[] = $sendAnnouncementJob;
        }
        if (empty($jobs)) {
            $announcement = Announcement::find($announcementId);
            if ($announcement !== null) {
                $announcement->update([
                    'dispatched_at' => now(),
                ]);
            }
        } else {
            Bus::batch($jobs)
                ->allowFailures()
                // 全対象の処理が一巡した日時を記録する。全員への送信成功を意味しない。
                ->finally(function (Batch $batch) use ($announcementId) {
                    $announcement = Announcement::find($announcementId);
                    if ($announcement !== null) {
                        $announcement->update([
                            'dispatched_at' => now(),
                        ]);
                    }
                })
                ->dispatch();
        }
    }

    /**
     * @return Collection<int, User>
     */
    private function recipientsFor(Announcement $announcement): Collection
    {
        $query = User::query()
            ->where('role', UserRole::Student->value)
            ->where('status', UserStatus::InProgress->value);

        $query = match ($announcement->target_type) {
            AnnouncementTargetType::AllStudents => $query,

            AnnouncementTargetType::Certification => $query->whereHas(
                'enrollments',
                function (Builder $enrollmentQuery) use ($announcement): void {
                    $enrollmentQuery->where(
                        'certification_id',
                        $announcement->target_certification_id
                    );
                }
            ),

            AnnouncementTargetType::User => $query->whereKey(
                $announcement->target_user_id
            ),
        };

        return $query->get();
    }
}
