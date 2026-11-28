<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Enums\AnnouncementTargetType;
use App\Jobs\DispatchAnnouncementJob;
use App\Jobs\SendAnnouncementJob;
use App\Mail\InvitationMail;
use App\Models\Announcement;
use App\Models\ChatMessage;
use App\Models\Invitation;
use App\Models\User;
use App\Notifications\Auth\AnnouncementNotification;
use App\Notifications\Auth\ChatMessageReceivedNotification;
use Illuminate\Bus\PendingBatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

class QueuedNotificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_notification_is_queued(): void
    {
        // Arrange
        Queue::fake();

        $user = User::factory()->create();
        $chatMessage = ChatMessage::factory()->create();

        // Act
        $user->notify(new ChatMessageReceivedNotification($chatMessage));

        // Assert
        Queue::assertPushed(SendQueuedNotifications::class, 2);

        Queue::assertPushed(SendQueuedNotifications::class,
            function (SendQueuedNotifications $job): bool {
                return $job->notification instanceof ChatMessageReceivedNotification;
            }
        );

        Queue::assertPushed(SendQueuedNotifications::class,
            function (SendQueuedNotifications $job) use ($user): bool {
                return $job->notifiables->first()->id === $user->id;
            }
        );

        Queue::assertPushed(SendQueuedNotifications::class,
            function (SendQueuedNotifications $job): bool {
                return $job->channels === ['database'];
            }
        );

        Queue::assertPushed(SendQueuedNotifications::class,
            function (SendQueuedNotifications $job): bool {
                return $job->channels === ['mail'];
            }
        );
    }

    public function test_invitation_mail_is_queued(): void
    {
        // Arrange
        Mail::fake();

        $user = User::factory()->create();
        $invitation = Invitation::factory(['user_id' => $user->id])->create();

        // Act
        Mail::send(new InvitationMail($invitation));

        // Assert
        Mail::assertQueued(InvitationMail::class, 1);
        Mail::assertQueued(InvitationMail::class,
            function (InvitationMail $mail) use ($user): bool {
                return $mail->invitation->user_id === $user->id;
            }
        );
    }

    public function test_dispatch_announcement_job_creates_a_batch_for_active_students(): void
    {
        // Arrange
        Bus::fake();

        $firstInProgressUser = User::factory()->student()->inProgress()->create();
        $secondInProgressUser = User::factory()->student()->inProgress()->create();

        User::factory()->student()->graduated()->create();

        $announcement = Announcement::factory(['target_type' => AnnouncementTargetType::AllStudents])->create();

        // Act
        $job = new DispatchAnnouncementJob($announcement);
        $job->handle();

        // Assert
        Bus::assertBatchCount(1);
        Bus::assertBatched(function (PendingBatch $batch) use ($firstInProgressUser, $secondInProgressUser): bool {
            $jobUser = [];
            foreach ($batch->jobs as $job) {
                $jobUser[] = $job->getUser()->id;
            }

            $expectedUsers = [
                $firstInProgressUser->id,
                $secondInProgressUser->id,
            ];

            sort($jobUser);
            sort($expectedUsers);

            return $jobUser === $expectedUsers;
        });
    }

    public function test_send_announcement_job_does_not_duplicate_database_notification_on_retry(): void
    {
        // Arrange
        config(['mail.default' => 'array']);

        $student = User::factory()->student()->inProgress()->create();
        $announcement = Announcement::factory()->forUser($student)->create();
        $job = new SendAnnouncementJob($announcement, $student);
        $mailAttempts = 0;
        $sentMails = 0;

        Event::listen(NotificationSending::class, function (NotificationSending $event) use (&$mailAttempts): void {
            if ($event->notification instanceof AnnouncementNotification && $event->channel === 'mail') {
                $mailAttempts++;

                if ($mailAttempts === 1) {
                    throw new TransportException('Mail transport failed');
                }
            }
        });

        Event::listen(NotificationSent::class, function (NotificationSent $event) use (&$sentMails): void {
            if ($event->notification instanceof AnnouncementNotification && $event->channel === 'mail') {
                $sentMails++;
            }
        });

        // Act
        try {
            $job->handle();
            $this->fail('初回のメール送信が失敗しませんでした。');
        } catch (TransportException $e) {
            $this->assertSame('Mail transport failed', $e->getMessage());
        }

        $this->assertSame(1, $student->notifications()->count());
        $notificationId = $student->notifications()->sole()->id;
        $this->assertSame(1, $announcement->refresh()->dispatched_count);
        $this->assertSame(0, $sentMails);

        $job->handle();

        // Assert
        $this->assertSame(1, $student->notifications()->count());
        $this->assertSame($notificationId, $student->notifications()->sole()->id);
        $this->assertSame(1, $announcement->refresh()->dispatched_count);
        $this->assertSame(2, $mailAttempts);
        $this->assertSame(1, $sentMails);
    }

    public function test_invitation_mail_is_queued_only_after_transaction_commits(): void
    {
        // Arrange
        config(['queue.default' => 'database']);

        $this->assertDatabaseCount('jobs', 0);

        // Act
        DB::transaction(function (): void {
            $invitation = Invitation::factory()->create();

            Mail::send(new InvitationMail($invitation));

            $this->assertDatabaseCount('jobs', 0);
        });

        // Assert
        $this->assertDatabaseCount('jobs', 1);

        $job = DB::table('jobs')->sole();
        $payload = json_decode($job->payload, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(InvitationMail::class, $payload['displayName']);
    }

    public function test_invitation_mail_is_not_queued_when_transaction_rolls_back(): void
    {
        // Arrange
        config(['queue.default' => 'database']);

        $this->assertDatabaseCount('jobs', 0);

        // Act
        DB::beginTransaction();

        try {
            $invitation = Invitation::factory()->create();

            Mail::send(new InvitationMail($invitation));

            $this->assertDatabaseHas('invitations', ['id' => $invitation->id]);
            $this->assertDatabaseCount('jobs', 0);
        } finally {
            DB::rollBack();
        }

        // Assert
        $this->assertDatabaseMissing('invitations', ['id' => $invitation->id]);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_announcement_is_marked_as_dispatched_after_batch_finishes(): void
    {
        // Arrange
        config([
            'queue.default' => 'database',
            'mail.default' => 'array',
        ]);

        $students = User::factory()->count(2)->student()->inProgress()->create();
        $announcement = Announcement::factory()->allStudents()->create();

        // Act
        $job = new DispatchAnnouncementJob($announcement);
        $job->handle();

        $this->assertDatabaseCount('jobs', 2);
        $this->assertSame(0, $announcement->refresh()->dispatched_count);
        $this->assertNull($announcement->dispatched_at);

        $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0])
            ->assertSuccessful();

        $this->assertDatabaseCount('jobs', 1);
        $this->assertSame(1, $announcement->refresh()->dispatched_count);
        $this->assertNull($announcement->dispatched_at);

        $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0])
            ->assertSuccessful();

        // Assert
        $this->assertDatabaseCount('jobs', 0);
        $this->assertSame(2, $announcement->refresh()->dispatched_count);
        $this->assertNotNull($announcement->dispatched_at);

        foreach ($students as $student) {
            $this->assertSame(1, $student->notifications()->count());
        }
    }

    public function test_announcement_job_is_retried_by_worker_with_backoff(): void
    {
        // Arrange
        config([
            'queue.default' => 'database',
            'mail.default' => 'array',
        ]);

        $this->travelTo(now()->startOfSecond());
        $student = User::factory()->student()->inProgress()->create();
        $announcement = Announcement::factory()->forUser($student)->create();
        $mailAttempts = 0;

        Event::listen(NotificationSending::class, function (NotificationSending $event) use (&$mailAttempts): void {
            if ($event->notification instanceof AnnouncementNotification && $event->channel === 'mail') {
                $mailAttempts++;

                if ($mailAttempts <= 3) {
                    throw new TransportException('Temporary mail transport failure');
                }
            }
        });

        // Act
        (new DispatchAnnouncementJob($announcement))->handle();

        foreach ([10, 30, 60] as $index => $delay) {
            $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0])
                ->assertSuccessful();

            $this->assertDatabaseCount('jobs', 1);
            $this->assertDatabaseCount('failed_jobs', 0);

            $queuedJob = DB::table('jobs')->sole();
            $this->assertSame($index + 1, (int) $queuedJob->attempts);
            $this->assertSame(now()->timestamp + $delay, (int) $queuedJob->available_at);

            $this->travel($delay - 1)->seconds();
            $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0])
                ->assertSuccessful();
            $this->assertSame($index + 1, $mailAttempts);

            $this->travel(1)->seconds();
        }

        $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0])
            ->assertSuccessful();

        // Assert
        $this->assertSame(4, $mailAttempts);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
        $this->assertSame(1, $student->notifications()->count());
        $this->assertSame(1, $announcement->refresh()->dispatched_count);
        $this->assertNotNull($announcement->dispatched_at);
    }

    public function test_failed_announcement_job_can_be_requeued_after_exhausting_retries(): void
    {
        // Arrange
        config([
            'queue.default' => 'database',
            'mail.default' => 'array',
        ]);

        $this->travelTo(now()->startOfSecond());
        $student = User::factory()->student()->inProgress()->create();
        $announcement = Announcement::factory()->forUser($student)->create();
        $mailAttempts = 0;
        $shouldFail = true;

        Event::listen(NotificationSending::class, function (NotificationSending $event) use (&$mailAttempts, &$shouldFail): void {
            if ($event->notification instanceof AnnouncementNotification && $event->channel === 'mail') {
                $mailAttempts++;

                if ($shouldFail) {
                    throw new TransportException('Mail transport failed');
                }
            }
        });

        // Act
        (new DispatchAnnouncementJob($announcement))->handle();

        foreach ([10, 30, 60, 0] as $delay) {
            $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0])
                ->assertSuccessful();

            if ($delay > 0) {
                $this->travel($delay)->seconds();
            }
        }

        $this->assertSame(4, $mailAttempts);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 1);

        $failedJob = DB::table('failed_jobs')->sole();
        $this->assertStringContainsString('Mail transport failed', $failedJob->exception);

        $this->assertSame(1, $student->notifications()->count());
        $notificationId = $student->notifications()->sole()->id;
        $this->assertSame(1, $announcement->refresh()->dispatched_count);

        $shouldFail = false;

        $this->artisan('queue:retry', ['id' => [$failedJob->uuid]])
            ->assertSuccessful();

        $this->assertDatabaseCount('failed_jobs', 0);
        $this->assertDatabaseCount('jobs', 1);

        $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0])
            ->assertSuccessful();

        // Assert
        $this->assertSame(5, $mailAttempts);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
        $this->assertSame(1, $student->notifications()->count());
        $this->assertSame($notificationId, $student->notifications()->sole()->id);
        $this->assertSame(1, $announcement->refresh()->dispatched_count);
    }
}
