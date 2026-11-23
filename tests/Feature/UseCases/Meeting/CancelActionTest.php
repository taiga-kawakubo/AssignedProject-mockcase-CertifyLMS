<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\Meeting;

use App\Enums\MeetingQuotaTransactionType;
use App\Enums\MeetingStatus;
use App\Exceptions\Mentoring\MeetingAlreadyStartedException;
use App\Exceptions\Mentoring\MeetingStatusTransitionException;
use App\Models\Enrollment;
use App\Models\Meeting;
use App\Models\User;
use App\Notifications\Auth\MeetingCanceledNotification;
use App\Services\GoogleCalendarService;
use App\Services\GoogleOAuthService;
use App\Services\MeetingQuotaService;
use App\UseCases\Meeting\CancelAction;
use App\UseCases\MeetingQuota\ConsumeQuotaAction;
use Carbon\Carbon;
use Google\Client;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class CancelActionTest extends TestCase
{
    use RefreshDatabase;

    public function test_student_cancels_refunds_quota_and_notifies_the_coach(): void
    {
        // Arrange
        $this->travelTo(Carbon::parse('2026-11-23 08:00:00'));
        Notification::fake();
        $student = User::factory()->student()->inProgress()->create(['max_meetings' => 3]);
        $coach = User::factory()->coach()->inProgress()->create(['meeting_url' => 'https://meet.example.com/action-test']);
        $enrollment = Enrollment::factory()->for($student, 'user')->learning()->create();

        $scheduledAt = now()->addWeek()->setTime(10, 0);
        $meeting = Meeting::factory()->forCoach($coach)->forEnrollment($enrollment)->reserved()->create(['scheduled_at' => $scheduledAt]);
        app(ConsumeQuotaAction::class)($student, $meeting->id);
        $actor = $student;
        $recipient = $coach;

        // Act
        app(CancelAction::class)($meeting, $actor);

        // Assert
        $this->assertSame(MeetingStatus::Canceled, $meeting->refresh()->status);
        $this->assertSame($actor->id, $meeting->canceled_by_user_id);
        $this->assertTrue(now()->equalTo($meeting->canceled_at));
        $this->assertSame(3, app(MeetingQuotaService::class)->remaining($student));
        $refund = $student->meetingQuotaTransactions()->where('type', MeetingQuotaTransactionType::Refunded)->sole();
        $this->assertSame(1, $refund->amount);
        $this->assertSame($meeting->id, $refund->related_meeting_id);
        Notification::assertSentTo($recipient, MeetingCanceledNotification::class);
        Notification::assertCount(1);
    }

    public function test_coach_cancels_refunds_quota_and_notifies_the_student(): void
    {
        // Arrange
        $this->travelTo(Carbon::parse('2026-11-23 08:00:00'));
        Notification::fake();
        $student = User::factory()->student()->inProgress()->create(['max_meetings' => 3]);
        $coach = User::factory()->coach()->inProgress()->create(['meeting_url' => 'https://meet.example.com/action-test']);
        $enrollment = Enrollment::factory()->for($student, 'user')->learning()->create();

        $scheduledAt = now()->addWeek()->setTime(10, 0);
        $meeting = Meeting::factory()->forCoach($coach)->forEnrollment($enrollment)->reserved()->create(['scheduled_at' => $scheduledAt]);
        app(ConsumeQuotaAction::class)($student, $meeting->id);
        $actor = $coach;
        $recipient = $student;

        // Act
        app(CancelAction::class)($meeting, $actor);

        // Assert
        $this->assertSame(MeetingStatus::Canceled, $meeting->refresh()->status);
        $this->assertSame($actor->id, $meeting->canceled_by_user_id);
        $this->assertTrue(now()->equalTo($meeting->canceled_at));
        $this->assertSame(3, app(MeetingQuotaService::class)->remaining($student));
        $refund = $student->meetingQuotaTransactions()->where('type', MeetingQuotaTransactionType::Refunded)->sole();
        $this->assertSame(1, $refund->amount);
        $this->assertSame($meeting->id, $refund->related_meeting_id);
        Notification::assertSentTo($recipient, MeetingCanceledNotification::class);
        Notification::assertCount(1);
    }

    public function test_does_not_refund_an_already_canceled_meeting_again(): void
    {
        // Arrange
        $this->travelTo(Carbon::parse('2026-11-23 08:00:00'));
        Notification::fake();
        $student = User::factory()->student()->inProgress()->create(['max_meetings' => 3]);
        $coach = User::factory()->coach()->inProgress()->create(['meeting_url' => 'https://meet.example.com/action-test']);
        $enrollment = Enrollment::factory()->for($student, 'user')->learning()->create();

        $scheduledAt = now()->addWeek()->setTime(10, 0);
        $meeting = Meeting::factory()->forCoach($coach)->forEnrollment($enrollment)->reserved()->create(['scheduled_at' => $scheduledAt]);
        app(ConsumeQuotaAction::class)($student, $meeting->id);
        // Act
        $action = app(CancelAction::class);
        $action($meeting, $student);
        Notification::fake();

        $this->expectException(MeetingStatusTransitionException::class);
        // Act
        try {
            $action($meeting, $student);
        } finally {
            // Assert
            $this->assertSame(1, $student->meetingQuotaTransactions()->where('type', MeetingQuotaTransactionType::Refunded)->count());
            $this->assertSame(3, app(MeetingQuotaService::class)->remaining($student));
            Notification::assertNothingSent();
        }
    }

    public function test_rejects_a_meeting_that_has_already_started(): void
    {
        // Arrange
        $this->travelTo(Carbon::parse('2026-11-23 08:00:00'));
        Notification::fake();
        $student = User::factory()->student()->inProgress()->create(['max_meetings' => 3]);
        $coach = User::factory()->coach()->inProgress()->create(['meeting_url' => 'https://meet.example.com/action-test']);
        $enrollment = Enrollment::factory()->for($student, 'user')->learning()->create();

        $scheduledAt = now()->addWeek()->setTime(10, 0);
        $meeting = Meeting::factory()->forCoach($coach)->forEnrollment($enrollment)->reserved()->create(['scheduled_at' => now()]);
        app(ConsumeQuotaAction::class)($student, $meeting->id);

        $this->expectException(MeetingAlreadyStartedException::class);
        // Act
        try {
            app(CancelAction::class)($meeting, $student);
        } finally {
            // Assert
            $this->assertSame(MeetingStatus::Reserved, $meeting->refresh()->status);
            $this->assertNull($meeting->canceled_at);
            $this->assertSame(2, app(MeetingQuotaService::class)->remaining($student));
            Notification::assertNothingSent();
        }
    }

    public function test_deletes_the_google_event_when_canceling(): void
    {
        // Arrange
        $this->travelTo(Carbon::parse('2026-11-23 08:00:00'));
        Notification::fake();
        $student = User::factory()->student()->inProgress()->create(['max_meetings' => 3]);
        $coach = User::factory()->coach()->inProgress()->create(['meeting_url' => 'https://meet.example.com/action-test']);
        $enrollment = Enrollment::factory()->for($student, 'user')->learning()->create();

        $scheduledAt = now()->addWeek()->setTime(10, 0);
        $coach->googleCredential()->create([
            'access_token' => 'test-access-token',
            'refresh_token' => 'test-refresh-token',
            'google_sub' => 'test-account-'.$coach->id,
            'expires_at' => now()->addHour(),
            'calendar_id' => 'primary',
            'connected_at' => now(),
        ]);
        $meeting = Meeting::factory()->forCoach($coach)->forEnrollment($enrollment)->reserved()->create([
            'scheduled_at' => $scheduledAt,
            'google_calendar_event_id' => 'action-event',
        ]);
        app(ConsumeQuotaAction::class)($student, $meeting->id);
        $client = Mockery::mock(Client::class, [[]])->makePartial();
        $client->shouldReceive('execute')->once()
            ->withArgs(fn ($request, $expectedClass) => $request->getMethod() === 'DELETE'
                && $request->getUri()->getPath() === '/calendar/v3/calendars/primary/events/action-event')
            ->andReturn(null);
        $oauthService = new GoogleOAuthService($client);
        $googleCalendarService = new GoogleCalendarService($oauthService);
        $this->instance(GoogleCalendarService::class, $googleCalendarService);

        // Act
        app(CancelAction::class)($meeting, $student);

        // Assert
        $this->assertSame(MeetingStatus::Canceled, $meeting->refresh()->status);
        $this->assertNull($meeting->google_calendar_event_id);
        $this->assertSame(3, app(MeetingQuotaService::class)->remaining($student));
        $this->assertSame(1, $student->meetingQuotaTransactions()->where('type', MeetingQuotaTransactionType::Refunded)->count());
        Notification::assertSentTo($coach, MeetingCanceledNotification::class);
    }

    public function test_preserves_the_cancellation_and_refund_when_google_deletion_fails(): void
    {
        // Arrange
        $this->travelTo(Carbon::parse('2026-11-23 08:00:00'));
        Notification::fake();
        $student = User::factory()->student()->inProgress()->create(['max_meetings' => 3]);
        $coach = User::factory()->coach()->inProgress()->create(['meeting_url' => 'https://meet.example.com/action-test']);
        $enrollment = Enrollment::factory()->for($student, 'user')->learning()->create();

        $scheduledAt = now()->addWeek()->setTime(10, 0);
        $coach->googleCredential()->create([
            'access_token' => 'test-access-token',
            'refresh_token' => 'test-refresh-token',
            'google_sub' => 'test-account-'.$coach->id,
            'expires_at' => now()->addHour(),
            'calendar_id' => 'primary',
            'connected_at' => now(),
        ]);
        $meeting = Meeting::factory()->forCoach($coach)->forEnrollment($enrollment)->reserved()->create([
            'scheduled_at' => $scheduledAt,
            'google_calendar_event_id' => 'action-event',
        ]);
        app(ConsumeQuotaAction::class)($student, $meeting->id);
        $client = Mockery::mock(Client::class, [[]])->makePartial();
        $client->shouldReceive('execute')->once()
            ->withArgs(fn ($request, $expectedClass) => $request->getMethod() === 'DELETE'
                && $request->getUri()->getPath() === '/calendar/v3/calendars/primary/events/action-event')
            ->andThrow(new RuntimeException('予定削除失敗'));
        $oauthService = new GoogleOAuthService($client);
        $googleCalendarService = new GoogleCalendarService($oauthService);
        $this->instance(GoogleCalendarService::class, $googleCalendarService);

        // Act
        app(CancelAction::class)($meeting, $student);

        // Assert
        $this->assertSame(MeetingStatus::Canceled, $meeting->refresh()->status);
        $this->assertSame('action-event', $meeting->google_calendar_event_id);
        $this->assertSame(3, app(MeetingQuotaService::class)->remaining($student));
        $this->assertSame(1, $student->meetingQuotaTransactions()->where('type', MeetingQuotaTransactionType::Refunded)->count());
        Notification::assertSentTo($coach, MeetingCanceledNotification::class);
    }
}
