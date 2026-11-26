<?php

namespace App\Jobs;

use App\Enums\AnnouncementTargetType;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Announcement;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use App\Notifications\Auth\AnnouncementNotification;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mime\Exception\RfcComplianceException;

class DispatchAnnouncementJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Create a new job instance.
     */
    public function __construct(
        private Announcement $announcement,
    ){}

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        $recipients = $this->recipientsFor($this->announcement);

        $dispatchedCount = 0;

        foreach ($recipients as $recipient) {
            $notification = new AnnouncementNotification($this->announcement);
            $notification->id = (string) Str::uuid();

            try {
                Notification::sendNow($recipient, $notification, ['database']);
            } catch (QueryException $e) {
                report($e);

                continue;
            }

            $dispatchedCount++;

            try {
                Notification::sendNow($recipient, $notification, ['mail']);
            } catch (TransportExceptionInterface|RfcComplianceException $e) {
                report($e);
            }
        }

        $this->announcement->update([
            'dispatched_count' => $dispatchedCount,
            'dispatched_at' => now(),
        ]);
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
