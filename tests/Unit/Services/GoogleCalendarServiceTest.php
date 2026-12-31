<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Models\Meeting;
use App\Models\User;
use App\Services\GoogleCalendarService;
use App\Services\GoogleOAuthService;
use Carbon\Carbon;
use Google\Client;
use Google\Service\Calendar\Error as GoogleCalendarError;
use Google\Service\Calendar\Event;
use Google\Service\Calendar\FreeBusyCalendar;
use Google\Service\Calendar\FreeBusyResponse;
use Google\Service\Calendar\TimePeriod;
use Google\Service\Exception as GoogleServiceException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

#[Group('external-api')]
class GoogleCalendarServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_busy_periods_returns_calendar_busy_times_as_carbon_instances(): void
    {
        // Arrange
        $now = now()->startOfSecond();
        $this->travelTo($now);

        $user = User::factory()->coach()->create();
        $credential = $user->googleCredential()->create([
            'access_token' => 'test-access-token',
            'refresh_token' => 'test-refresh-token',
            'google_sub' => 'test-account-123',
            'expires_at' => $now->copy()->addHour(),
            'calendar_id' => 'primary',
            'connected_at' => $now,
        ]);

        $start = Carbon::parse('2026-10-23 00:00:00', 'Asia/Tokyo');
        $end = $start->copy()->addDay();

        $busyPeriod = new TimePeriod([
            'start' => '2026-10-23T10:00:00+09:00',
            'end' => '2026-10-23T11:00:00+09:00',
        ]);

        $calendarResult = new FreeBusyCalendar([
            'busy' => [$busyPeriod],
            'errors' => [],
        ]);

        $googleResponse = new FreeBusyResponse([
            'calendars' => [
                'primary' => $calendarResult,
            ],
        ]);

        $client = Mockery::mock(Client::class, [[]])->makePartial();
        foreach ([
            'execute',
            'fetchAccessTokenWithRefreshToken',
            'fetchAccessTokenWithAuthCode',
            'verifyIdToken',
        ] as $method) {
            $client->shouldReceive($method)
                ->byDefault()
                ->andThrow(new \RuntimeException(
                    "Google Clientの{$method}にモックが設定されていません。",
                ));
        }

        $client->shouldReceive('execute')
            ->once()
            ->andReturn($googleResponse);

        $oauthService = new GoogleOAuthService($client);

        $service = new GoogleCalendarService($oauthService);

        // Act
        $result = $service->busyPeriods($credential, $start, $end);

        // Assert
        $this->assertCount(1, $result);

        $this->assertInstanceOf(Carbon::class, $result[0]['start']);
        $this->assertInstanceOf(Carbon::class, $result[0]['end']);

        $this->assertSame(
            '2026-10-23T10:00:00+09:00',
            $result[0]['start']->toRfc3339String(),
        );

        $this->assertSame(
            '2026-10-23T11:00:00+09:00',
            $result[0]['end']->toRfc3339String()
        );
    }

    public function test_busy_periods_throws_when_the_requested_calendar_result_is_missing(): void
    {
        // Arrange
        $now = now()->startOfSecond();
        $this->travelTo($now);

        $user = User::factory()->coach()->create();
        $credential = $user->googleCredential()->create([
            'access_token' => 'test-access-token',
            'refresh_token' => 'test-refresh-token',
            'google_sub' => 'test-account-123',
            'expires_at' => $now->copy()->addHour(),
            'calendar_id' => 'primary',
            'connected_at' => $now,
        ]);

        $start = Carbon::parse('2026-10-23 00:00:00', 'Asia/Tokyo');
        $end = $start->copy()->addDay();

        $googleResponse = new FreeBusyResponse([
            'calendars' => [],
        ]);

        $client = Mockery::mock(Client::class, [[]])->makePartial();
        foreach ([
            'execute',
            'fetchAccessTokenWithRefreshToken',
            'fetchAccessTokenWithAuthCode',
            'verifyIdToken',
        ] as $method) {
            $client->shouldReceive($method)
                ->byDefault()
                ->andThrow(new \RuntimeException(
                    "Google Clientの{$method}にモックが設定されていません。",
                ));
        }

        $client->shouldReceive('execute')
            ->once()
            ->andReturn($googleResponse);

        $oauthService = new GoogleOAuthService($client);

        $service = new GoogleCalendarService($oauthService);

        // Assert
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('GoogleCalendarの情報の取得に失敗しました。');

        // Act
        $service->busyPeriods($credential, $start, $end);
    }

    public function test_busy_periods_throws_when_the_calendar_result_contains_errors(): void
    {
        // Arrange
        $now = now()->startOfSecond();
        $this->travelTo($now);

        $user = User::factory()->coach()->create();
        $credential = $user->googleCredential()->create([
            'access_token' => 'test-access-token',
            'refresh_token' => 'test-refresh-token',
            'google_sub' => 'test-account-123',
            'expires_at' => $now->copy()->addHour(),
            'calendar_id' => 'primary',
            'connected_at' => $now,
        ]);

        $start = Carbon::parse('2026-10-23 00:00:00', 'Asia/Tokyo');
        $end = $start->copy()->addDay();

        $error = new GoogleCalendarError([
            'domain' => 'global',
            'reason' => 'internalError',
        ]);

        $calendarResult = new FreeBusyCalendar([
            'busy' => [],
            'errors' => [$error],
        ]);

        $googleResponse = new FreeBusyResponse([
            'calendars' => [
                'primary' => $calendarResult,
            ],
        ]);

        $client = Mockery::mock(Client::class, [[]])->makePartial();
        foreach ([
            'execute',
            'fetchAccessTokenWithRefreshToken',
            'fetchAccessTokenWithAuthCode',
            'verifyIdToken',
        ] as $method) {
            $client->shouldReceive($method)
                ->byDefault()
                ->andThrow(new \RuntimeException(
                    "Google Clientの{$method}にモックが設定されていません。",
                ));
        }

        $client->shouldReceive('execute')
            ->once()
            ->andReturn($googleResponse);

        $oauthService = new GoogleOAuthService($client);

        $service = new GoogleCalendarService($oauthService);

        // Assert
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('GoogleCalendarの情報の取得に失敗しました。');

        // Act
        $service->busyPeriods($credential, $start, $end);
    }

    public function test_create_meeting_event_sends_the_meeting_details_and_returns_the_event_id(): void
    {
        // Arrange
        $now = now()->startOfSecond();
        $this->travelTo($now);

        $user = User::factory()->coach()->create();
        $student = User::factory()->student()->create();
        $credential = $user->googleCredential()->create([
            'access_token' => 'test-access-token',
            'refresh_token' => 'test-refresh-token',
            'google_sub' => 'test-account-123',
            'expires_at' => $now->copy()->addHour(),
            'calendar_id' => 'primary',
            'connected_at' => $now,
        ]);

        $start = Carbon::parse('2026-10-23 10:00:00', 'Asia/Tokyo');

        $meeting = Meeting::factory()->reserved()->forCoach($user)->forStudent($student)->create([
            'scheduled_at' => $start,
        ]);

        $googleResponse = new Event([
            'id' => 'test-event-123',
        ]);

        $capturedRequest = null;
        $body = null;

        $client = Mockery::mock(Client::class, [[]])->makePartial();
        foreach ([
            'execute',
            'fetchAccessTokenWithRefreshToken',
            'fetchAccessTokenWithAuthCode',
            'verifyIdToken',
        ] as $method) {
            $client->shouldReceive($method)
                ->byDefault()
                ->andThrow(new \RuntimeException(
                    "Google Clientの{$method}にモックが設定されていません。",
                ));
        }

        $client->shouldReceive('execute')
            ->withArgs(function ($request, $expectedClass) use (&$body, &$capturedRequest): bool {
                $body = json_decode((string) $request->getBody(), true);
                $capturedRequest = $request;

                return true;
            })
            ->once()
            ->andReturn($googleResponse);

        $oauthService = new GoogleOAuthService($client);

        $service = new GoogleCalendarService($oauthService);

        // Act
        $result = $service->createMeetingEvent($credential, $meeting);

        // Assert
        $this->assertSame('test-event-123', $result);

        $actualStart = Carbon::parse($body['start']['dateTime']);
        $actualStart->setTimezone('Asia/Tokyo');
        $formattedStart = $actualStart->toRfc3339String();
        $this->assertSame(
            '2026-10-23T10:00:00+09:00',
            $formattedStart
        );

        $actualEnd = Carbon::parse($body['end']['dateTime']);
        $actualEnd->setTimezone('Asia/Tokyo');
        $formattedEnd = $actualEnd->toRfc3339String();
        $this->assertSame(
            '2026-10-23T11:00:00+09:00',
            $formattedEnd,
        );

        $this->assertStringContainsString('/calendars/primary/events',
            (string) $capturedRequest->getUri(),
        );
        $this->assertSame($meeting->meeting_url_snapshot, $body['description']);
    }

    public function test_delete_meeting_event_sends_a_delete_request_for_the_stored_event_id(): void
    {
        // Arrange
        $now = now()->startOfSecond();
        $this->travelTo($now);

        $user = User::factory()->coach()->create();
        $student = User::factory()->student()->create();
        $credential = $user->googleCredential()->create([
            'access_token' => 'test-access-token',
            'refresh_token' => 'test-refresh-token',
            'google_sub' => 'test-account-123',
            'expires_at' => $now->copy()->addHour(),
            'calendar_id' => 'primary',
            'connected_at' => $now,
        ]);

        $start = Carbon::parse('2026-10-23 10:00:00', 'Asia/Tokyo');

        $meeting = Meeting::factory()->reserved()->forCoach($user)->forStudent($student)->create([
            'scheduled_at' => $start,
            'google_calendar_event_id' => 'test-event-123',
        ]);

        $client = Mockery::mock(Client::class, [[]])->makePartial();
        foreach ([
            'execute',
            'fetchAccessTokenWithRefreshToken',
            'fetchAccessTokenWithAuthCode',
            'verifyIdToken',
        ] as $method) {
            $client->shouldReceive($method)
                ->byDefault()
                ->andThrow(new \RuntimeException(
                    "Google Clientの{$method}にモックが設定されていません。",
                ));
        }

        $client->shouldReceive('execute')
            ->withArgs(function ($request, $expectedClass) use (&$body, &$capturedRequest): bool {
                $body = json_decode((string) $request->getBody(), true);
                $capturedRequest = $request;

                return true;
            })
            ->once()
            ->andReturnNull();

        $oauthService = new GoogleOAuthService($client);

        $service = new GoogleCalendarService($oauthService);

        // Act
        $service->deleteMeetingEvent($credential, $meeting);

        // Assert
        $this->assertSame(null, $body);
        $this->assertSame('DELETE', $capturedRequest->getMethod());
        $url = (string) $capturedRequest->getUri();
        $this->assertSame(
            'https://www.googleapis.com/calendar/v3/calendars/primary/events/test-event-123',
            $url
        );
    }

    public function test_create_meeting_event_throws_when_the_event_id_is_missing(): void
    {
        // Arrange
        $now = now()->startOfSecond();
        $this->travelTo($now);

        $user = User::factory()->coach()->create();
        $student = User::factory()->student()->create();
        $credential = $user->googleCredential()->create([
            'access_token' => 'test-access-token',
            'refresh_token' => 'test-refresh-token',
            'google_sub' => 'test-account-123',
            'expires_at' => $now->copy()->addHour(),
            'calendar_id' => 'primary',
            'connected_at' => $now,
        ]);

        $start = Carbon::parse('2026-10-23 10:00:00', 'Asia/Tokyo');

        $meeting = Meeting::factory()->reserved()->forCoach($user)->forStudent($student)->create([
            'scheduled_at' => $start,
        ]);

        $client = Mockery::mock(Client::class, [[]])->makePartial();
        foreach ([
            'execute',
            'fetchAccessTokenWithRefreshToken',
            'fetchAccessTokenWithAuthCode',
            'verifyIdToken',
        ] as $method) {
            $client->shouldReceive($method)
                ->byDefault()
                ->andThrow(new \RuntimeException(
                    "Google Clientの{$method}にモックが設定されていません。",
                ));
        }

        $googleResponse = new Event([]);

        $client->shouldReceive('execute')
            ->once()
            ->andReturn($googleResponse);

        $oauthService = new GoogleOAuthService($client);

        $service = new GoogleCalendarService($oauthService);

        // Assert
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('GoogleCalendarの登録に失敗しました。');

        // Act
        $service->createMeetingEvent($credential, $meeting);
    }

    public function test_create_meeting_event_succeeds_after_refreshing_an_expired_token(): void
    {
        // Arrange
        $now = now()->startOfSecond();
        $this->travelTo($now);

        $user = User::factory()->coach()->create();
        $student = User::factory()->student()->create();
        $credential = $user->googleCredential()->create([
            'access_token' => 'test-access-token',
            'refresh_token' => 'test-refresh-token',
            'google_sub' => 'test-account-123',
            'expires_at' => $now->copy()->subHour(),
            'calendar_id' => 'primary',
            'connected_at' => $now,
        ]);

        $start = Carbon::parse('2026-10-23 10:00:00', 'Asia/Tokyo');

        $meeting = Meeting::factory()->reserved()->forCoach($user)->forStudent($student)->create([
            'scheduled_at' => $start,
        ]);

        $client = Mockery::mock(Client::class, [[]])->makePartial();
        foreach ([
            'execute',
            'fetchAccessTokenWithRefreshToken',
            'fetchAccessTokenWithAuthCode',
            'verifyIdToken',
        ] as $method) {
            $client->shouldReceive($method)
                ->byDefault()
                ->andThrow(new \RuntimeException(
                    "Google Clientの{$method}にモックが設定されていません。",
                ));
        }

        $googleResponse = new Event(['id' => 'test-event-123']);
        $tokens = [
            'access_token' => 'refreshed-access-token',
            'expires_in' => 3600,
        ];

        $client->shouldReceive('fetchAccessTokenWithRefreshToken')
            ->once()
            ->with($credential->refresh_token)
            ->andReturn($tokens);

        $client->shouldReceive('execute')
            ->once()
            ->andReturn($googleResponse);

        $oauthService = new GoogleOAuthService($client);
        $service = new GoogleCalendarService($oauthService);

        // Act
        $result = $service->createMeetingEvent($credential, $meeting);

        // Assert
        $this->assertSame('test-event-123', $result);
        $credential->refresh();
        $this->assertSame('refreshed-access-token', $credential->access_token);
        $this->assertSame(
            'refreshed-access-token',
            $client->getAccessToken()['access_token'],
        );
    }

    public function test_create_meeting_event_does_not_send_a_request_when_token_refresh_fails(): void
    {
        // Arrange
        $now = now()->startOfSecond();
        $this->travelTo($now);

        $user = User::factory()->coach()->create();
        $student = User::factory()->student()->create();
        $credential = $user->googleCredential()->create([
            'access_token' => 'test-access-token',
            'refresh_token' => 'test-refresh-token',
            'google_sub' => 'test-account-123',
            'expires_at' => $now->copy()->subHour(),
            'calendar_id' => 'primary',
            'connected_at' => $now,
        ]);

        $start = Carbon::parse('2026-10-23 10:00:00', 'Asia/Tokyo');

        $meeting = Meeting::factory()->reserved()->forCoach($user)->forStudent($student)->create([
            'scheduled_at' => $start,
        ]);

        $client = Mockery::mock(Client::class, [[]])->makePartial();
        foreach ([
            'execute',
            'fetchAccessTokenWithRefreshToken',
            'fetchAccessTokenWithAuthCode',
            'verifyIdToken',
        ] as $method) {
            $client->shouldReceive($method)
                ->byDefault()
                ->andThrow(new \RuntimeException(
                    "Google Clientの{$method}にモックが設定されていません。",
                ));
        }

        $tokens = [
            'error' => 'invalid_grant',
        ];

        $client->shouldReceive('fetchAccessTokenWithRefreshToken')
            ->once()
            ->with($credential->refresh_token)
            ->andReturn($tokens);

        $client->shouldNotReceive('execute');

        $oauthService = new GoogleOAuthService($client);
        $service = new GoogleCalendarService($oauthService);

        // Assert
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Googleのトークン取得に失敗しました。');

        // Act
        $service->createMeetingEvent($credential, $meeting);
    }

    public function test_delete_meeting_event_propagates_a_not_found_error(): void
    {
        // Arrange
        $now = now()->startOfSecond();
        $this->travelTo($now);

        $user = User::factory()->coach()->create();
        $student = User::factory()->student()->create();
        $credential = $user->googleCredential()->create([
            'access_token' => 'test-access-token',
            'refresh_token' => 'test-refresh-token',
            'google_sub' => 'test-account-123',
            'expires_at' => $now->copy()->addHour(),
            'calendar_id' => 'primary',
            'connected_at' => $now,
        ]);

        $start = Carbon::parse('2026-10-23 10:00:00', 'Asia/Tokyo');

        $meeting = Meeting::factory()->reserved()->forCoach($user)->forStudent($student)->create([
            'scheduled_at' => $start,
            'google_calendar_event_id' => 'test-event-123',
        ]);

        $client = Mockery::mock(Client::class, [[]])->makePartial();
        foreach ([
            'execute',
            'fetchAccessTokenWithRefreshToken',
            'fetchAccessTokenWithAuthCode',
            'verifyIdToken',
        ] as $method) {
            $client->shouldReceive($method)
                ->byDefault()
                ->andThrow(new \RuntimeException(
                    "Google Clientの{$method}にモックが設定されていません。",
                ));
        }

        $client->shouldReceive('execute')
            ->once()
            ->andThrow(new GoogleServiceException('Not Found', 404));

        $oauthService = new GoogleOAuthService($client);

        $service = new GoogleCalendarService($oauthService);

        // Assert
        $this->expectException(GoogleServiceException::class);
        $this->expectExceptionCode(404);

        // Act
        $service->deleteMeetingEvent($credential, $meeting);
    }
}
