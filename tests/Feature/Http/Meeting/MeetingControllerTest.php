<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Meeting;

use App\Enums\MeetingQuotaTransactionType;
use App\Enums\MeetingStatus;
use App\Models\Certification;
use App\Models\CoachAvailability;
use App\Models\Enrollment;
use App\Models\Meeting;
use App\Models\User;
use App\Services\GoogleCalendarService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

class MeetingControllerTest extends TestCase
{
    use RefreshDatabase;

    private function attachCoach(Certification $certification, User $coach, User $admin): void
    {
        $certification->coaches()->attach($coach->id, [
            'id' => (string) Str::ulid(),
            'assigned_by_user_id' => $admin->id,
            'assigned_at' => now(),
            'unassigned_at' => null,
        ]);
    }

    public function test_student_index_lists_only_own_meetings(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $otherStudent = User::factory()->student()->inProgress()->create();
        $coach = User::factory()->coach()->create();
        $own = Meeting::factory()->reserved()->forCoach($coach)->forStudent($student)->create([
            'scheduled_at' => now()->addDays(3)->startOfHour(),
        ]);
        $other = Meeting::factory()->reserved()->forCoach($coach)->forStudent($otherStudent)->create([
            'scheduled_at' => now()->addDays(4)->startOfHour(),
        ]);

        $response = $this->actingAs($student)->get(route('meetings.index'));

        $response->assertOk();
        $response->assertViewIs('meeting.index');
        $response->assertViewHas('meetings', fn ($meetings) => $meetings->contains('id', $own->id)
            && ! $meetings->contains('id', $other->id));
    }

    public function test_show_blocks_third_party(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $thirdParty = User::factory()->student()->inProgress()->create();
        $coach = User::factory()->coach()->create();
        $meeting = Meeting::factory()->reserved()->forCoach($coach)->forStudent($student)->create();

        $response = $this->actingAs($thirdParty)->get(route('meetings.show', $meeting));

        $response->assertForbidden();
    }

    public function test_show_allows_owner(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $coach = User::factory()->coach()->create();
        $meeting = Meeting::factory()->reserved()->forCoach($coach)->forStudent($student)->create();

        $this->actingAs($student)->get(route('meetings.show', $meeting))->assertOk();
        $this->actingAs($coach)->get(route('meetings.show', $meeting))->assertOk();
    }

    public function test_create_requires_enrollment_ownership(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $other = User::factory()->student()->inProgress()->create();
        $coach = User::factory()->coach()->create();
        $admin = User::factory()->admin()->create();
        $certification = Certification::factory()->published()->create();
        $this->attachCoach($certification, $coach, $admin);
        $foreignEnrollment = Enrollment::factory()->for($other, 'user')->for($certification)->learning()->create();

        $response = $this->actingAs($student)->get(route('meetings.create', $foreignEnrollment));

        $response->assertForbidden();
    }

    public function test_store_creates_meeting_for_owner(): void
    {
        $student = User::factory()->student()->inProgress()->create(['max_meetings' => 3]);
        $admin = User::factory()->admin()->create();
        $coach = User::factory()->coach()->inProgress()->create([
            'meeting_url' => 'https://meet.example.com/coach-room',
        ]);
        $certification = Certification::factory()->published()->create();
        $this->attachCoach($certification, $coach, $admin);
        CoachAvailability::factory()->forCoach($coach)->onDay(1)->timeRange('09:00:00', '18:00:00')->create();

        $enrollment = Enrollment::factory()->for($student, 'user')->for($certification)->learning()->create();
        $scheduledAt = now()->startOfDay()->next(Carbon::MONDAY)->setTime(10, 0); // 次の月曜 10:00(未来)

        $response = $this->actingAs($student)->post(route('meetings.store', $enrollment), [
            'scheduled_at' => $scheduledAt->format('Y-m-d\TH:i:s'),
            'topic' => '相談したい',
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('meetings', [
            'student_id' => $student->id,
            'coach_id' => $coach->id,
            'enrollment_id' => $enrollment->id,
            'status' => MeetingStatus::Reserved->value,
        ]);
    }

    public function test_store_rejects_non_zero_minutes(): void
    {
        $student = User::factory()->student()->inProgress()->create(['max_meetings' => 3]);
        $admin = User::factory()->admin()->create();
        $coach = User::factory()->coach()->create();
        $certification = Certification::factory()->published()->create();
        $this->attachCoach($certification, $coach, $admin);
        CoachAvailability::factory()->forCoach($coach)->onDay(1)->timeRange('09:00:00', '18:00:00')->create();
        $enrollment = Enrollment::factory()->for($student, 'user')->for($certification)->learning()->create();

        $scheduledAt = now()->startOfDay()->next(Carbon::MONDAY)->setTime(10, 30); // 次の月曜 10:30(分が 0 でない=不正)
        $response = $this->actingAs($student)->post(route('meetings.store', $enrollment), [
            'scheduled_at' => $scheduledAt->format('Y-m-d\TH:i:s'),
            'topic' => '相談したい',
        ]);

        $response->assertSessionHasErrors('scheduled_at');
        $this->assertDatabaseCount('meetings', 0);
    }

    public function test_cancel_blocks_third_party(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $thirdParty = User::factory()->student()->inProgress()->create();
        $coach = User::factory()->coach()->create();
        $meeting = Meeting::factory()->reserved()->forCoach($coach)->forStudent($student)->create([
            'scheduled_at' => now()->addDays(3)->startOfHour(),
        ]);

        $response = $this->actingAs($thirdParty)->post(route('meetings.cancel', $meeting));

        $response->assertForbidden();
        $this->assertSame(MeetingStatus::Reserved, $meeting->fresh()->status);
    }

    public function test_cancel_allows_owner(): void
    {
        $student = User::factory()->student()->inProgress()->create(['max_meetings' => 5]);
        $coach = User::factory()->coach()->create();
        $meeting = Meeting::factory()->reserved()->forCoach($coach)->forStudent($student)->create([
            'scheduled_at' => now()->addDays(3)->startOfHour(),
        ]);

        $response = $this->actingAs($student)->post(route('meetings.cancel', $meeting));

        $response->assertRedirect();
        $this->assertSame(MeetingStatus::Canceled, $meeting->fresh()->status);
    }

    public function test_index_as_coach_only_lists_own_meetings(): void
    {
        $coach = User::factory()->coach()->create();
        $otherCoach = User::factory()->coach()->create();
        $student = User::factory()->student()->create();
        $own = Meeting::factory()->reserved()->forCoach($coach)->forStudent($student)->create([
            'scheduled_at' => now()->addDays(3)->startOfHour(),
        ]);
        $other = Meeting::factory()->reserved()->forCoach($otherCoach)->forStudent($student)->create([
            'scheduled_at' => now()->addDays(4)->startOfHour(),
        ]);

        $response = $this->actingAs($coach)->get(route('coach.meetings.index'));

        $response->assertOk();
        $response->assertViewIs('meeting.coach.index');
        $response->assertViewHas('meetings', fn ($meetings) => $meetings->contains('id', $own->id)
            && ! $meetings->contains('id', $other->id));
    }

    public function test_upsert_memo_only_for_assigned_coach(): void
    {
        $coach = User::factory()->coach()->create();
        $otherCoach = User::factory()->coach()->create();
        $student = User::factory()->student()->create();
        $meeting = Meeting::factory()->completed()->forCoach($coach)->forStudent($student)->create();

        $response = $this->actingAs($otherCoach)->put(route('coach.meetings.memo', $meeting), [
            'body' => '他人のメモを書く試み',
        ]);

        $response->assertForbidden();
        $this->assertDatabaseMissing('meeting_memos', ['meeting_id' => $meeting->id]);
    }

    public function test_upsert_memo_succeeds_for_assigned_coach(): void
    {
        $coach = User::factory()->coach()->create();
        $student = User::factory()->student()->create();
        $meeting = Meeting::factory()->completed()->forCoach($coach)->forStudent($student)->create();

        $response = $this->actingAs($coach)->put(route('coach.meetings.memo', $meeting), [
            'body' => '初回面談メモ',
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('meeting_memos', [
            'meeting_id' => $meeting->id,
            'body' => '初回面談メモ',
        ]);
    }

    public function test_fetch_availability_returns_json_slots(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $admin = User::factory()->admin()->create();
        $coach = User::factory()->coach()->create();
        $certification = Certification::factory()->published()->create();
        $this->attachCoach($certification, $coach, $admin);
        CoachAvailability::factory()->forCoach($coach)->onDay(1)->timeRange('09:00:00', '12:00:00')->create();
        $enrollment = Enrollment::factory()->for($student, 'user')->for($certification)->learning()->create();

        $date = now()->startOfDay()->next(Carbon::MONDAY)->format('Y-m-d'); // 次の月曜(未来)
        $response = $this->actingAs($student)->getJson(
            route('meetings.availability', $enrollment)."?date={$date}"
        );

        $response->assertOk();
        $response->assertJsonStructure([
            'date',
            'slots' => [
                '*' => ['slot_start', 'slot_end', 'available_coach_count'],
            ],
        ]);
        $this->assertCount(3, $response->json('slots'));
    }

    public function test_graduated_student_cannot_access_create(): void
    {
        $student = User::factory()->student()->graduated()->create();
        $admin = User::factory()->admin()->create();
        $coach = User::factory()->coach()->create();
        $certification = Certification::factory()->published()->create();
        $this->attachCoach($certification, $coach, $admin);
        $enrollment = Enrollment::factory()->for($student, 'user')->for($certification)->learning()->create();

        $response = $this->actingAs($student)->get(route('meetings.create', $enrollment));

        $response->assertForbidden();
    }

    public function test_store_allows_rebooking_a_canceled_coach_slot(): void
    {
        // Arrange: キャンセル済み面談が残る同じコーチ・同じ日時を再予約する。
        $student = User::factory()->student()->inProgress()->create(['max_meetings' => 3]);
        $otherStudent = User::factory()->student()->create();
        $admin = User::factory()->admin()->create();
        $coach = User::factory()->coach()->inProgress()->create([
            'meeting_url' => 'https://meet.example.com/coach-room',
        ]);
        $certification = Certification::factory()->published()->create();
        $this->attachCoach($certification, $coach, $admin);
        CoachAvailability::factory()->forCoach($coach)->onDay(1)->timeRange('09:00:00', '18:00:00')->create();
        $enrollment = Enrollment::factory()->for($student, 'user')->for($certification)->learning()->create();
        $scheduledAt = now()->startOfDay()->next(Carbon::MONDAY)->setTime(10, 0); // 次の月曜 10:00(未来)

        $canceledMeeting = Meeting::factory()->canceled()->forCoach($coach)->forStudent($otherStudent)->create([
            'scheduled_at' => $scheduledAt,
        ]);

        // Act
        $response = $this->actingAs($student)
            ->from(route('meetings.create', $enrollment))
            ->post(route('meetings.store', $enrollment), [
                'scheduled_at' => $scheduledAt->format('Y-m-d\TH:i:s'),
                'topic' => '相談したい',
            ]);

        // Assert: キャンセル済みの履歴を残したまま、新しい予約が成立する。
        $response->assertSessionHasNoErrors();
        $response->assertSessionMissing('error');
        $meeting = Meeting::query()
            ->where('coach_id', $coach->id)
            ->where('scheduled_at', $scheduledAt)
            ->where('status', MeetingStatus::Reserved)
            ->sole();

        $response->assertRedirect(route('meetings.show', $meeting));
        $this->assertSame($student->id, $meeting->student_id);
        $this->assertSame($enrollment->id, $meeting->enrollment_id);
        $this->assertSame(MeetingStatus::Canceled, $canceledMeeting->fresh()->status);
    }

    public function test_cancel_refunds_meeting_quota(): void
    {
        // Arrange
        $student = User::factory()->student()->inProgress()->create(['max_meetings' => 5]);
        $coach = User::factory()->coach()->create();
        $meeting = Meeting::factory()->reserved()->forCoach($coach)->forStudent($student)->create([
            'scheduled_at' => now()->addDays(3)->startOfHour(),
        ]);

        // Act
        $response = $this->actingAs($student)->post(route('meetings.cancel', $meeting));

        // Assert
        $response->assertRedirect();
        $this->assertSame(MeetingStatus::Canceled, $meeting->fresh()->status);
        $this->assertDatabaseHas('meeting_quota_transactions', [
            'user_id' => $student->id,
            'related_meeting_id' => $meeting->id,
            'type' => MeetingQuotaTransactionType::Refunded->value,
            'amount' => 1,
        ]);
    }

    #[Group('external-api')]
    public function test_store_creates_a_google_calendar_event_and_saves_its_id(): void
    {
        // Arrange
        $now = now()->startOfSecond();
        $this->travelTo($now);

        $coach = User::factory()->coach()->inProgress()->create([
            'meeting_url' => 'https://meet.example.com/coach-room',
        ]);
        $coach->googleCredential()->create([
            'access_token' => 'test-access-token',
            'refresh_token' => 'test-refresh-token',
            'google_sub' => 'test-account-123',
            'expires_at' => $now->copy()->addHour(),
            'calendar_id' => 'primary',
            'connected_at' => $now,
        ]);
        CoachAvailability::factory()->forCoach($coach)->onDay(1)->timeRange('09:00:00', '18:00:00')->create();
        $student = User::factory()->student()->inprogress()->create(['max_meetings' => 3]);
        $admin = User::factory()->admin()->create();
        $certification = Certification::factory()->published()->create();

        $this->attachCoach($certification, $coach, $admin);
        $enrollment = Enrollment::factory()->for($student, 'user')->for($certification)->learning()->create();

        $scheduledAt = now()->startOfDay()->next(Carbon::MONDAY)->setTime(10, 0); // 次の月曜 10:00(未来)

        $googleCalendarService = Mockery::mock(GoogleCalendarService::class);
        $googleCalendarService->shouldReceive('busyPeriods')
            ->twice()
            ->andReturn([]);
        $googleCalendarService->shouldReceive('createMeetingEvent')
            ->once()
            ->andReturn('test-event-123');
        $this->instance(GoogleCalendarService::class, $googleCalendarService);

        // Act
        $response = $this->actingAs($student)->post(route('meetings.store', $enrollment), [
            'scheduled_at' => $scheduledAt->format('Y-m-d\TH:i:s'),
            'topic' => '相談したい',
        ]);

        // Assert
        $meeting = Meeting::query()
            ->where('enrollment_id', $enrollment->id)
            ->where('student_id', $student->id)
            ->firstOrFail();
        $response->assertRedirect(route('meetings.show', $meeting));
        $this->assertDatabaseHas('meetings', [
            'student_id' => $student->id,
            'coach_id' => $coach->id,
            'enrollment_id' => $enrollment->id,
            'status' => MeetingStatus::Reserved->value,
            'google_calendar_event_id' => 'test-event-123',
        ]);
    }

    #[Group('external-api')]
    public function test_store_skips_google_calendar_when_the_coach_is_not_connected(): void
    {
        // Arrange
        $now = now()->startOfSecond();
        $this->travelTo($now);

        $coach = User::factory()->coach()->inProgress()->create([
            'meeting_url' => 'https://meet.example.com/coach-room',
        ]);

        CoachAvailability::factory()->forCoach($coach)->onDay(1)->timeRange('09:00:00', '18:00:00')->create();
        $student = User::factory()->student()->inprogress()->create(['max_meetings' => 3]);
        $admin = User::factory()->admin()->create();
        $certification = Certification::factory()->published()->create();

        $this->attachCoach($certification, $coach, $admin);
        $enrollment = Enrollment::factory()->for($student, 'user')->for($certification)->learning()->create();

        $scheduledAt = now()->startOfDay()->next(Carbon::MONDAY)->setTime(10, 0); // 次の月曜 10:00(未来)

        $googleCalendarService = Mockery::mock(GoogleCalendarService::class);
        $googleCalendarService->shouldNotReceive('busyPeriods');
        $googleCalendarService->shouldNotReceive('createMeetingEvent');
        $this->instance(GoogleCalendarService::class, $googleCalendarService);

        // Act
        $response = $this->actingAs($student)->post(route('meetings.store', $enrollment), [
            'scheduled_at' => $scheduledAt->format('Y-m-d\TH:i:s'),
            'topic' => '相談したい',
        ]);

        // Assert
        $meeting = Meeting::query()
            ->where('enrollment_id', $enrollment->id)
            ->where('student_id', $student->id)
            ->firstOrFail();
        $response->assertRedirect(route('meetings.show', $meeting));
        $this->assertNull($coach->googleCredential);
        $this->assertDatabaseHas('meetings', [
            'student_id' => $student->id,
            'coach_id' => $coach->id,
            'enrollment_id' => $enrollment->id,
            'status' => MeetingStatus::Reserved->value,
            'google_calendar_event_id' => null,
        ]);
    }

    #[Group('external-api')]
    public function test_store_preserves_the_reservation_when_google_calendar_event_creation_fails(): void
    {
        // Arrange
        $now = now()->startOfSecond();
        $this->travelTo($now);

        $coach = User::factory()->coach()->inProgress()->create([
            'meeting_url' => 'https://meet.example.com/coach-room',
        ]);
        $coach->googleCredential()->create([
            'access_token' => 'test-access-token',
            'refresh_token' => 'test-refresh-token',
            'google_sub' => 'test-account-123',
            'expires_at' => $now->copy()->addHour(),
            'calendar_id' => 'primary',
            'connected_at' => $now,
        ]);
        CoachAvailability::factory()->forCoach($coach)->onDay(1)->timeRange('09:00:00', '18:00:00')->create();
        $student = User::factory()->student()->inprogress()->create(['max_meetings' => 3]);
        $admin = User::factory()->admin()->create();
        $certification = Certification::factory()->published()->create();

        $this->attachCoach($certification, $coach, $admin);
        $enrollment = Enrollment::factory()->for($student, 'user')->for($certification)->learning()->create();

        $scheduledAt = now()->startOfDay()->next(Carbon::MONDAY)->setTime(10, 0); // 次の月曜 10:00(未来)

        $googleCalendarService = Mockery::mock(GoogleCalendarService::class);
        $googleCalendarService->shouldReceive('busyPeriods')
            ->twice()
            ->andReturn([]);
        $googleCalendarService->shouldReceive('createMeetingEvent')
            ->once()
            ->andThrow(new \RuntimeException('GoogleCalendarの登録に失敗しました。'));
        $this->instance(GoogleCalendarService::class, $googleCalendarService);

        // Act
        $response = $this->actingAs($student)->post(route('meetings.store', $enrollment), [
            'scheduled_at' => $scheduledAt->format('Y-m-d\TH:i:s'),
            'topic' => '相談したい',
        ]);

        // Assert
        $meeting = Meeting::query()
            ->where('enrollment_id', $enrollment->id)
            ->where('student_id', $student->id)
            ->firstOrFail();
        $response->assertRedirect(route('meetings.show', $meeting));
        $this->assertDatabaseHas('meetings', [
            'student_id' => $student->id,
            'coach_id' => $coach->id,
            'enrollment_id' => $enrollment->id,
            'status' => MeetingStatus::Reserved->value,
            'google_calendar_event_id' => null,
        ]);
    }

    #[Group('external-api')]
    public function test_cancel_deletes_the_google_calendar_event(): void
    {
        // Arrange
        $now = now()->startOfSecond();
        $this->travelTo($now);

        $coach = User::factory()->coach()->inProgress()->create([
            'meeting_url' => 'https://meet.example.com/coach-room',
        ]);
        $coach->googleCredential()->create([
            'access_token' => 'test-access-token',
            'refresh_token' => 'test-refresh-token',
            'google_sub' => 'test-account-123',
            'expires_at' => $now->copy()->addHour(),
            'calendar_id' => 'primary',
            'connected_at' => $now,
        ]);
        CoachAvailability::factory()->forCoach($coach)->onDay(1)->timeRange('09:00:00', '18:00:00')->create();
        $student = User::factory()->student()->inprogress()->create(['max_meetings' => 3]);
        $admin = User::factory()->admin()->create();
        $certification = Certification::factory()->published()->create();

        $this->attachCoach($certification, $coach, $admin);
        $enrollment = Enrollment::factory()->for($student, 'user')->for($certification)->learning()->create();

        $scheduledAt = now()->startOfDay()->next(Carbon::MONDAY)->setTime(10, 0); // 次の月曜 10:00(未来)

        $googleCalendarService = Mockery::mock(GoogleCalendarService::class);
        $googleCalendarService->shouldReceive('deleteMeetingEvent')
            ->once()
            ->andReturnNull();
        $this->instance(GoogleCalendarService::class, $googleCalendarService);

        $meeting = Meeting::create([
            'enrollment_id' => $enrollment->id,
            'coach_id' => $coach->id,
            'student_id' => $student->id,
            'scheduled_at' => $scheduledAt,
            'status' => MeetingStatus::Reserved->value,
            'topic' => '相談したい',
            'meeting_url_snapshot' => $coach->meeting_url,
            'google_calendar_event_id' => 'test-event-123',
        ]);

        // Act
        $response = $this->actingAs($student)->post(route('meetings.cancel', $meeting));

        // Assert
        $meeting = Meeting::query()
            ->where('enrollment_id', $enrollment->id)
            ->where('student_id', $student->id)
            ->firstOrFail();
        $response->assertRedirect(route('meetings.show', $meeting));
        $this->assertDatabaseHas('meetings', [
            'id' => $meeting->id,
            'status' => MeetingStatus::Canceled->value,
        ]);
    }

    #[Group('external-api')]
    public function test_cancel_succeeds_and_preserves_the_event_id_when_google_calendar_deletion_fails(): void
    {
        // Arrange
        $now = now()->startOfSecond();
        $this->travelTo($now);

        $coach = User::factory()->coach()->inProgress()->create([
            'meeting_url' => 'https://meet.example.com/coach-room',
        ]);
        $coach->googleCredential()->create([
            'access_token' => 'test-access-token',
            'refresh_token' => 'test-refresh-token',
            'google_sub' => 'test-account-123',
            'expires_at' => $now->copy()->addHour(),
            'calendar_id' => 'primary',
            'connected_at' => $now,
        ]);
        CoachAvailability::factory()->forCoach($coach)->onDay(1)->timeRange('09:00:00', '18:00:00')->create();
        $student = User::factory()->student()->inprogress()->create(['max_meetings' => 3]);
        $admin = User::factory()->admin()->create();
        $certification = Certification::factory()->published()->create();

        $this->attachCoach($certification, $coach, $admin);
        $enrollment = Enrollment::factory()->for($student, 'user')->for($certification)->learning()->create();

        $scheduledAt = now()->startOfDay()->next(Carbon::MONDAY)->setTime(10, 0); // 次の月曜 10:00(未来)

        $googleCalendarService = Mockery::mock(GoogleCalendarService::class);
        $googleCalendarService->shouldReceive('deleteMeetingEvent')
            ->once()
            ->andThrow(new \RuntimeException('GoogleCalendarの削除に失敗しました。'));
        $this->instance(GoogleCalendarService::class, $googleCalendarService);

        $meeting = Meeting::create([
            'enrollment_id' => $enrollment->id,
            'coach_id' => $coach->id,
            'student_id' => $student->id,
            'scheduled_at' => $scheduledAt,
            'status' => MeetingStatus::Reserved->value,
            'topic' => '相談したい',
            'meeting_url_snapshot' => $coach->meeting_url,
            'google_calendar_event_id' => 'test-event-123',
        ]);

        // Act
        $response = $this->actingAs($student)->post(route('meetings.cancel', $meeting));

        // Assert
        $meeting = Meeting::query()
            ->where('enrollment_id', $enrollment->id)
            ->where('student_id', $student->id)
            ->firstOrFail();
        $response->assertRedirect(route('meetings.show', $meeting));
        $this->assertDatabaseHas('meetings', [
            'id' => $meeting->id,
            'status' => MeetingStatus::Canceled->value,
            'google_calendar_event_id' => 'test-event-123',
        ]);
    }

    #[Group('external-api')]
    public function test_store_assigns_a_coach_without_overlapping_google_calendar_events(): void
    {
        // Arrange
        $now = now()->startOfSecond();
        $this->travelTo($now);

        $Unavailablecoach = User::factory()->coach()->inProgress()->create([
            'meeting_url' => 'https://meet.example.com/coach-room',
        ]);

        $availablecoach = User::factory()->coach()->inProgress()->create();

        $Unavailablecoach->googleCredential()->create([
            'access_token' => 'Unavailablecoach-test-access-token',
            'refresh_token' => 'Unavailablecoach-test-refresh-token',
            'google_sub' => 'Unavailablecoach-test-account-123',
            'expires_at' => $now->copy()->addHour(),
            'calendar_id' => 'primary',
            'connected_at' => $now,
        ]);

        $availablecoach->googleCredential()->create([
            'access_token' => 'availablecoach-test-access-token',
            'refresh_token' => 'availablecoach-test-refresh-token',
            'google_sub' => 'availablecoach-test-account-123',
            'expires_at' => $now->copy()->addHour(),
            'calendar_id' => 'primary',
            'connected_at' => $now,
        ]);

        CoachAvailability::factory()->forCoach($Unavailablecoach)->onDay(1)->timeRange('09:00:00', '18:00:00')->create();
        CoachAvailability::factory()->forCoach($availablecoach)->onDay(1)->timeRange('09:00:00', '18:00:00')->create();

        $student = User::factory()->student()->inprogress()->create(['max_meetings' => 3]);
        $admin = User::factory()->admin()->create();
        $certification = Certification::factory()->published()->create();

        $this->attachCoach($certification, $Unavailablecoach, $admin);
        $this->attachCoach($certification, $availablecoach, $admin);
        $enrollment = Enrollment::factory()->for($student, 'user')->for($certification)->learning()->create();

        $scheduledAt = now()->startOfDay()->next(Carbon::MONDAY)->setTime(10, 0); // 次の月曜 10:00(未来)

        $busyPeriods = [
            [
                'start' => $scheduledAt->copy()->addMinutes(20),
                'end' => $scheduledAt->copy()->addMinutes(40),
            ],
        ];
        $googleCalendarService = Mockery::mock(GoogleCalendarService::class);
        $googleCalendarService->shouldReceive('busyPeriods')
            ->with(
                Mockery::on(fn ($credential): bool => $credential->user_id === $Unavailablecoach->id),
                Mockery::type(Carbon::class),
                Mockery::type(Carbon::class),
            )
            ->twice()
            ->andReturn($busyPeriods);
        $googleCalendarService->shouldReceive('busyPeriods')
            ->with(
                Mockery::on(fn ($credential): bool => $credential->user_id === $availablecoach->id),
                Mockery::type(Carbon::class),
                Mockery::type(Carbon::class),
            )
            ->twice()
            ->andReturn([]);
        $googleCalendarService->shouldReceive('createMeetingEvent')
            ->once()
            ->andReturn('test-event-123');
        $this->instance(GoogleCalendarService::class, $googleCalendarService);

        // Act
        $response = $this->actingAs($student)->post(route('meetings.store', $enrollment), [
            'scheduled_at' => $scheduledAt->format('Y-m-d\TH:i:s'),
            'topic' => '相談したい',
        ]);

        // Assert
        $meeting = Meeting::query()
            ->where('enrollment_id', $enrollment->id)
            ->where('student_id', $student->id)
            ->firstOrFail();
        $response->assertRedirect(route('meetings.show', $meeting));
        $this->assertDatabaseHas('meetings', [
            'id' => $meeting->id,
            'student_id' => $student->id,
            'coach_id' => $availablecoach->id,
            'enrollment_id' => $enrollment->id,
            'status' => MeetingStatus::Reserved->value,
            'google_calendar_event_id' => 'test-event-123',
        ]);

    }
}
