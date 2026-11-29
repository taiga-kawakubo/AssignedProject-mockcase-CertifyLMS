<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Notification;

use App\Enums\MeetingStatus;
use App\Models\Certification;
use App\Models\Enrollment;
use App\Models\Meeting;
use App\Models\User;
use App\Notifications\Auth\MeetingCanceledNotification;
use App\Notifications\Auth\MeetingReservedNotification;
use Database\Seeders\MentoringSeeder;
use Database\Seeders\NotificationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

class SeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeded_meeting_notifications_reach_the_correct_users_and_open_meeting_details(): void
    {
        // Arrange
        $this->freezeTime();
        Notification::fake();

        $admin = User::factory()->admin()->create();
        $student = User::factory()->student()->inProgress()->create([
            'email' => 'student@certify-lms.test',
        ]);
        $coach = User::factory()->coach()->inProgress()->create([
            'email' => 'coach@certify-lms.test',
        ]);
        $certification = Certification::factory()->published()->create();
        $certification->coaches()->attach($coach->id, [
            'id' => (string) Str::ulid(),
            'assigned_by_user_id' => $admin->id,
            'assigned_at' => now(),
            'unassigned_at' => null,
        ]);
        Enrollment::factory()
            ->for($student, 'user')
            ->for($certification)
            ->learning()
            ->create();

        // Act: 面談を用意してから、その面談に紐づくDB通知を作る。
        $this->seed([MentoringSeeder::class, NotificationSeeder::class]);

        // Assert: 予約通知はコーチ、コーチによるキャンセル通知は受講生が受け取る。
        $reserved = Meeting::query()
            ->where('student_id', $student->id)
            ->where('status', MeetingStatus::Reserved->value)
            ->sole();
        $canceled = Meeting::query()
            ->where('student_id', $student->id)
            ->where('status', MeetingStatus::Canceled->value)
            ->sole();
        $reservedNotification = $coach->notifications()
            ->where('type', MeetingReservedNotification::class)
            ->sole();
        $canceledNotification = $student->notifications()
            ->where('type', MeetingCanceledNotification::class)
            ->sole();

        $this->assertSame($coach->id, $reserved->coach_id);
        $this->assertSame($coach->id, $canceled->canceled_by_user_id);
        $this->assertSame('meeting_reserved', $reservedNotification->data['notification_type']);
        $this->assertSame('meeting_canceled', $canceledNotification->data['notification_type']);
        $this->assertNull($reservedNotification->read_at);
        $this->assertNotNull($canceledNotification->read_at);
        $this->assertSame(0, $student->notifications()->where('type', MeetingReservedNotification::class)->count());
        $this->assertSame(0, $coach->notifications()->where('type', MeetingCanceledNotification::class)->count());

        // 通知クリックによる既読化・遷移と、遷移先の閲覧権限をまとめて確認する。
        foreach ([
            [$coach, $reservedNotification, $reserved],
            [$student, $canceledNotification, $canceled],
        ] as [$recipient, $notification, $meeting]) {
            $destination = route('meetings.show', $meeting);
            $this->assertSame($destination, $notification->data['url']);

            $this->actingAs($recipient)
                ->post(route('notifications.markAsRead', $notification))
                ->assertRedirect($destination);
            $this->assertNotNull($notification->fresh()->read_at);

            $this->get($destination)
                ->assertOk()
                ->assertViewIs('meeting.show')
                ->assertViewHas('meeting', fn (Meeting $actual): bool => $actual->is($meeting));
        }

        // SeederはDB通知だけを投入し、メールなどの配信処理を呼ばない。
        Notification::assertNothingSent();
    }
}
