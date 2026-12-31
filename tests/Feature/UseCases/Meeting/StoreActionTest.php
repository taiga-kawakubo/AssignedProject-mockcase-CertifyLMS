<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\Meeting;

use App\Enums\MeetingQuotaTransactionType;
use App\Enums\MeetingStatus;
use App\Exceptions\MeetingQuota\InsufficientMeetingQuotaException;
use App\Exceptions\Mentoring\MeetingOutOfAvailabilityException;
use App\Models\Certification;
use App\Models\CoachAvailability;
use App\Models\Enrollment;
use App\Models\Meeting;
use App\Models\MeetingQuotaTransaction;
use App\Models\User;
use App\Notifications\Auth\MeetingReservedNotification;
use App\Services\GoogleCalendarService;
use App\Services\MeetingQuotaService;
use App\UseCases\Meeting\StoreAction;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\TestCase;

class StoreActionTest extends TestCase
{
    use RefreshDatabase;

    public function test_reserves_a_meeting_consumes_one_quota_and_notifies_the_coach(): void
    {
        // Arrange
        $this->travelTo(Carbon::parse('2026-11-23 08:00:00'));
        Notification::fake();
        $student = User::factory()->student()->inProgress()->create(['max_meetings' => 3]);
        $coach = User::factory()->coach()->inProgress()->create(['meeting_url' => 'https://meet.example.com/action-test']);
        $certification = Certification::factory()->published()->create();
        $admin = User::factory()->admin()->create();
        $certification->coaches()->attach($coach->id, [
            'id' => (string) Str::ulid(),
            'assigned_by_user_id' => $admin->id,
            'assigned_at' => now(),
            'unassigned_at' => null,
        ]);
        CoachAvailability::factory()->forCoach($coach)->onDay(Carbon::MONDAY)
            ->timeRange('09:00:00', '12:00:00')->create();
        $enrollment = Enrollment::factory()->for($student, 'user')->for($certification)->learning()->create();

        $scheduledAt = now()->addWeek()->setTime(10, 0);

        // Act
        $meeting = app(StoreAction::class)($enrollment, ['scheduled_at' => $scheduledAt->toDateTimeString(), 'topic' => '学習相談']);

        // Assert
        $this->assertSame(MeetingStatus::Reserved, $meeting->status);
        $this->assertSame($enrollment->id, $meeting->enrollment_id);
        $this->assertSame($student->id, $meeting->student_id);
        $this->assertSame($coach->id, $meeting->coach_id);
        $this->assertSame($coach->meeting_url, $meeting->meeting_url_snapshot);
        $this->assertSame('学習相談', $meeting->topic);
        $this->assertTrue($scheduledAt->equalTo($meeting->scheduled_at));
        $this->assertSame(2, app(MeetingQuotaService::class)->remaining($student));
        $this->assertNull($meeting->google_calendar_event_id);
        $transaction = MeetingQuotaTransaction::query()->sole();
        $this->assertSame($transaction->id, $meeting->meeting_quota_transaction_id);
        $this->assertSame(MeetingQuotaTransactionType::Consumed, $transaction->type);
        $this->assertSame($meeting->id, $transaction->related_meeting_id);
        $this->assertSame(-1, $transaction->amount);
        Notification::assertSentTo($coach, MeetingReservedNotification::class);
        Notification::assertCount(1);
    }

    public function test_rejects_a_student_with_no_remaining_quota(): void
    {
        // Arrange
        $this->travelTo(Carbon::parse('2026-11-23 08:00:00'));
        Notification::fake();
        $student = User::factory()->student()->inProgress()->create(['max_meetings' => 0]);
        $coach = User::factory()->coach()->inProgress()->create(['meeting_url' => 'https://meet.example.com/action-test']);
        $certification = Certification::factory()->published()->create();
        $admin = User::factory()->admin()->create();
        $certification->coaches()->attach($coach->id, [
            'id' => (string) Str::ulid(),
            'assigned_by_user_id' => $admin->id,
            'assigned_at' => now(),
            'unassigned_at' => null,
        ]);
        CoachAvailability::factory()->forCoach($coach)->onDay(Carbon::MONDAY)
            ->timeRange('09:00:00', '12:00:00')->create();
        $enrollment = Enrollment::factory()->for($student, 'user')->for($certification)->learning()->create();

        $scheduledAt = now()->addWeek()->setTime(10, 0);

        $this->expectException(InsufficientMeetingQuotaException::class);
        // Act
        try {
            app(StoreAction::class)($enrollment, ['scheduled_at' => $scheduledAt->toDateTimeString(), 'topic' => '相談']);
        } finally {
            // Assert
            $this->assertDatabaseCount('meetings', 0);
            $this->assertDatabaseCount('meeting_quota_transactions', 0);
            Notification::assertNothingSent();
        }
    }

    public function test_rejects_an_occupied_slot_without_consuming_quota(): void
    {
        // Arrange
        $this->travelTo(Carbon::parse('2026-11-23 08:00:00'));
        Notification::fake();
        $student = User::factory()->student()->inProgress()->create(['max_meetings' => 3]);
        $coach = User::factory()->coach()->inProgress()->create(['meeting_url' => 'https://meet.example.com/action-test']);
        $certification = Certification::factory()->published()->create();
        $admin = User::factory()->admin()->create();
        $certification->coaches()->attach($coach->id, [
            'id' => (string) Str::ulid(),
            'assigned_by_user_id' => $admin->id,
            'assigned_at' => now(),
            'unassigned_at' => null,
        ]);
        CoachAvailability::factory()->forCoach($coach)->onDay(Carbon::MONDAY)
            ->timeRange('09:00:00', '12:00:00')->create();
        $enrollment = Enrollment::factory()->for($student, 'user')->for($certification)->learning()->create();

        $scheduledAt = now()->addWeek()->setTime(10, 0);
        Meeting::factory()->forCoach($coach)->reserved()->create(['scheduled_at' => $scheduledAt]);

        $this->expectException(MeetingOutOfAvailabilityException::class);
        // Act
        try {
            app(StoreAction::class)($enrollment, ['scheduled_at' => $scheduledAt->toDateTimeString(), 'topic' => '相談']);
        } finally {
            // Assert
            $this->assertDatabaseCount('meetings', 1);
            $this->assertDatabaseCount('meeting_quota_transactions', 0);
            $this->assertSame(3, app(MeetingQuotaService::class)->remaining($student));
            Notification::assertNothingSent();
        }
    }

    #[Group('external-api')]
    public function test_creates_the_google_event_and_saves_its_id(): void
    {
        // Arrange
        $this->travelTo(Carbon::parse('2026-11-23 08:00:00'));
        Notification::fake();
        $student = User::factory()->student()->inProgress()->create(['max_meetings' => 3]);
        $coach = User::factory()->coach()->inProgress()->create(['meeting_url' => 'https://meet.example.com/action-test']);
        $certification = Certification::factory()->published()->create();
        $admin = User::factory()->admin()->create();
        $certification->coaches()->attach($coach->id, [
            'id' => (string) Str::ulid(),
            'assigned_by_user_id' => $admin->id,
            'assigned_at' => now(),
            'unassigned_at' => null,
        ]);
        CoachAvailability::factory()->forCoach($coach)->onDay(Carbon::MONDAY)
            ->timeRange('09:00:00', '12:00:00')->create();
        $enrollment = Enrollment::factory()->for($student, 'user')->for($certification)->learning()->create();

        $scheduledAt = now()->addWeek()->setTime(10, 0);
        $coach->googleCredential()->create([
            'access_token' => 'test-access-token',
            'refresh_token' => 'test-refresh-token',
            'google_sub' => 'test-account-'.$coach->id,
            'expires_at' => now()->addHour(),
            'calendar_id' => 'primary',
            'connected_at' => now(),
        ]);

        $googleCalendarService = Mockery::mock(GoogleCalendarService::class);

        $googleCalendarService->shouldReceive('busyPeriods')
            ->twice()
            ->andReturn([]);

        $googleCalendarService->shouldReceive('createMeetingEvent')
            ->once()
            ->andReturn('action-event');

        $googleCalendarService->shouldReceive('deleteMeetingEvent')
            ->never();

        $this->instance(GoogleCalendarService::class, $googleCalendarService);

        // Act
        $meeting = app(StoreAction::class)($enrollment, ['scheduled_at' => $scheduledAt->toDateTimeString(), 'topic' => '相談']);

        // Assert
        $this->assertSame(MeetingStatus::Reserved, $meeting->refresh()->status);
        $this->assertSame('action-event', $meeting->google_calendar_event_id);
        $this->assertSame(2, app(MeetingQuotaService::class)->remaining($student));
        $this->assertDatabaseCount('meetings', 1);
        $this->assertDatabaseCount('meeting_quota_transactions', 1);
        Notification::assertSentTo($coach, MeetingReservedNotification::class);
    }

    #[Group('external-api')]
    public function test_preserves_the_reservation_and_consumption_when_google_creation_fails(): void
    {
        // Arrange
        $this->travelTo(Carbon::parse('2026-11-23 08:00:00'));
        Notification::fake();
        $student = User::factory()->student()->inProgress()->create(['max_meetings' => 3]);
        $coach = User::factory()->coach()->inProgress()->create(['meeting_url' => 'https://meet.example.com/action-test']);
        $certification = Certification::factory()->published()->create();
        $admin = User::factory()->admin()->create();
        $certification->coaches()->attach($coach->id, [
            'id' => (string) Str::ulid(),
            'assigned_by_user_id' => $admin->id,
            'assigned_at' => now(),
            'unassigned_at' => null,
        ]);
        CoachAvailability::factory()->forCoach($coach)->onDay(Carbon::MONDAY)
            ->timeRange('09:00:00', '12:00:00')->create();
        $enrollment = Enrollment::factory()->for($student, 'user')->for($certification)->learning()->create();

        $scheduledAt = now()->addWeek()->setTime(10, 0);
        $coach->googleCredential()->create([
            'access_token' => 'test-access-token',
            'refresh_token' => 'test-refresh-token',
            'google_sub' => 'test-account-'.$coach->id,
            'expires_at' => now()->addHour(),
            'calendar_id' => 'primary',
            'connected_at' => now(),
        ]);

        $googleCalendarService = Mockery::mock(GoogleCalendarService::class);

        $googleCalendarService->shouldReceive('busyPeriods')
            ->twice()
            ->andReturn([]);

        $googleCalendarService->shouldReceive('createMeetingEvent')
            ->once()
            ->andThrow(new RuntimeException('GoogleCalendarの登録に失敗しました。', 404));

        $googleCalendarService->shouldReceive('deleteMeetingEvent')
            ->never();

        $this->instance(GoogleCalendarService::class, $googleCalendarService);

        // Act
        $meeting = app(StoreAction::class)($enrollment, ['scheduled_at' => $scheduledAt->toDateTimeString(), 'topic' => '相談']);

        // Assert
        $this->assertSame(MeetingStatus::Reserved, $meeting->refresh()->status);
        $this->assertNull($meeting->google_calendar_event_id);
        $this->assertSame(2, app(MeetingQuotaService::class)->remaining($student));
        $this->assertDatabaseCount('meetings', 1);
        $this->assertDatabaseCount('meeting_quota_transactions', 1);
        Notification::assertSentTo($coach, MeetingReservedNotification::class);
    }

    #[Group('external-api')]
    public function test_reserves_using_lms_availability_when_google_lookup_fails(): void
    {
        // Arrange
        $this->travelTo(Carbon::parse('2026-11-23 08:00:00'));
        Notification::fake();
        $student = User::factory()->student()->inProgress()->create(['max_meetings' => 3]);
        $coach = User::factory()->coach()->inProgress()->create(['meeting_url' => 'https://meet.example.com/action-test']);
        $certification = Certification::factory()->published()->create();
        $admin = User::factory()->admin()->create();
        $certification->coaches()->attach($coach->id, [
            'id' => (string) Str::ulid(),
            'assigned_by_user_id' => $admin->id,
            'assigned_at' => now(),
            'unassigned_at' => null,
        ]);
        CoachAvailability::factory()->forCoach($coach)->onDay(Carbon::MONDAY)
            ->timeRange('09:00:00', '12:00:00')->create();
        $enrollment = Enrollment::factory()->for($student, 'user')->for($certification)->learning()->create();

        $scheduledAt = now()->addWeek()->setTime(10, 0);
        $coach->googleCredential()->create([
            'access_token' => 'test-access-token',
            'refresh_token' => 'test-refresh-token',
            'google_sub' => 'test-account-'.$coach->id,
            'expires_at' => now()->addHour(),
            'calendar_id' => 'primary',
            'connected_at' => now(),
        ]);

        $googleCalendarService = Mockery::mock(GoogleCalendarService::class);
        $googleCalendarService->shouldReceive('busyPeriods')
            ->twice()
            ->andThrow(new RuntimeException('GoogleCalendarの情報の取得に失敗しました。', 404));

        $googleCalendarService->shouldReceive('createMeetingEvent')
            ->once()
            ->andReturn('action-event');

        $googleCalendarService->shouldReceive('deleteMeetingEvent')
            ->never();

        $this->instance(GoogleCalendarService::class, $googleCalendarService);

        // Act
        $meeting = app(StoreAction::class)($enrollment, ['scheduled_at' => $scheduledAt->toDateTimeString(), 'topic' => '相談']);

        // Assert
        $this->assertSame(MeetingStatus::Reserved, $meeting->refresh()->status);
        $this->assertSame('action-event', $meeting->google_calendar_event_id);
        $this->assertSame(2, app(MeetingQuotaService::class)->remaining($student));
        $this->assertDatabaseCount('meetings', 1);
        $this->assertDatabaseCount('meeting_quota_transactions', 1);
        Notification::assertSentTo($coach, MeetingReservedNotification::class);
    }
}
