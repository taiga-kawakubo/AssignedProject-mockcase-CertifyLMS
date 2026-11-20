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
use App\Services\GoogleOAuthService;
use Carbon\Carbon;
use Google\Client;
use Google\Service\Calendar\Event;
use Google\Service\Calendar\FreeBusyCalendar;
use Google\Service\Calendar\FreeBusyResponse;
use Google\Service\Calendar\TimePeriod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Mockery;
use Psr\Http\Message\RequestInterface;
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

        // 予定照会で返す「予定なし」の応答を準備
        $freeBusyResponse = new FreeBusyResponse([
            'calendars' => [
                'primary' => new FreeBusyCalendar([
                    'busy' => [],
                    'errors' => [],
                ]),
            ],
        ]);

        $createMeetingEventResponse = new Event([
            'id' => 'test-event-123',
        ]);

        $client = Mockery::mock(Client::class, [[]])->makePartial();
        $client->shouldReceive('execute')
            ->times(3)
            ->andReturn($freeBusyResponse, $freeBusyResponse, $createMeetingEventResponse);

        $oauthService = new GoogleOAuthService($client);

        $service = new GoogleCalendarService($oauthService);

        $this->instance(GoogleCalendarService::class, $service);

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

        $client = Mockery::mock(Client::class, [[]])->makePartial();
        $client->shouldNotReceive('execute');

        $oauthService = new GoogleOAuthService($client);
        $service = new GoogleCalendarService($oauthService);

        $this->instance(GoogleCalendarService::class, $service);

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

        // 予定照会で返す「予定なし」の応答を準備
        $freeBusyResponse = new FreeBusyResponse([
            'calendars' => [
                'primary' => new FreeBusyCalendar([
                    'busy' => [],
                    'errors' => [],
                ]),
            ],
        ]);

        $client = Mockery::mock(Client::class, [[]])->makePartial();
        $client->shouldReceive('execute')
            ->twice()
            ->andReturn($freeBusyResponse, $freeBusyResponse);

        $client->shouldReceive('execute')
            ->once()
            ->andThrow(new \RuntimeException('GoogleCalendarの登録に失敗しました。'));

        $oauthService = new GoogleOAuthService($client);

        $service = new GoogleCalendarService($oauthService);

        $this->instance(GoogleCalendarService::class, $service);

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

        $client = Mockery::mock(Client::class, [[]])->makePartial();
        $client->shouldReceive('execute')
            ->once()
            ->withArgs(function (RequestInterface $request): bool {
                return $request->getMethod() === 'DELETE'
                    && $request->getUri()->getPath()
                        === '/calendar/v3/calendars/primary/events/test-event-123';
            })
            ->andReturn(null);

        $oauthService = new GoogleOAuthService($client);

        $service = new GoogleCalendarService($oauthService);

        $this->instance(GoogleCalendarService::class, $service);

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

        $client = Mockery::mock(Client::class, [[]])->makePartial();
        $client->shouldReceive('execute')
            ->once()
            ->andThrow(new \RuntimeException('GoogleCalendarの削除に失敗しました。'));

        $oauthService = new GoogleOAuthService($client);

        $service = new GoogleCalendarService($oauthService);

        $this->instance(GoogleCalendarService::class, $service);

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

        // Unavailablecoach 予定照会で返す「予定あり」の応答を準備
        $busyPeriod = new TimePeriod([
            'start' => $scheduledAt->copy()->addMinutes(20)->toRfc3339String(),
            'end' => $scheduledAt->copy()->addMinutes(40)->toRfc3339String(),
        ]);

        $busyResponseForUnavailablecoach = new FreeBusyResponse([
            'calendars' => [
                'primary' => new FreeBusyCalendar([
                    'busy' => [$busyPeriod],
                    'errors' => [],
                ]),
            ],
        ]);

        // availablecoach 予定照会で返す「予定なし」の応答を準備
        $freeBusyResponseavailablecoach = new FreeBusyResponse([
            'calendars' => [
                'primary' => new FreeBusyCalendar([
                    'busy' => [],
                    'errors' => [],
                ]),
            ],
        ]);

        $createMeetingEventResponse = new Event([
            'id' => 'test-event-123',
        ]);

        // Googleへの通信を差し替え、操作とコーチのトークンに応じた応答を返す。
        // 空き枠確認で2回、担当候補の確認で2回、予定登録で1回呼ばれることを検証する。
        $client = Mockery::mock(Client::class, [[]])->makePartial();
        $client->shouldReceive('execute')
            ->times(5)
            ->andReturnUsing(function ($request, $expectedClass) use (
                $client,
                $busyResponseForUnavailablecoach,
                $freeBusyResponseavailablecoach,
                $createMeetingEventResponse,
            ) {
                $accessToken = $client->getAccessToken()['access_token'];

                if ($request->getUri()->getPath() === '/calendar/v3/freeBusy') {
                    if ($accessToken === 'Unavailablecoach-test-access-token') {
                        return $busyResponseForUnavailablecoach;
                    } elseif ($accessToken === 'availablecoach-test-access-token') {
                        return $freeBusyResponseavailablecoach;
                    }
                }

                if (
                    $request->getMethod() === 'POST'
                    && $request->getUri()->getPath() === '/calendar/v3/calendars/primary/events'
                ) {
                    return $createMeetingEventResponse;
                }
            });

        $oauthService = new GoogleOAuthService($client);

        $service = new GoogleCalendarService($oauthService);

        $this->instance(GoogleCalendarService::class, $service);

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
