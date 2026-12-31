<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\GoogleCredential;
use App\Models\Meeting;
use Carbon\Carbon;
use Google\Service\Calendar;
use Google\Service\Calendar\Event;
use Google\Service\Calendar\FreeBusyCalendar;
use Google\Service\Calendar\FreeBusyRequest;
use RuntimeException;

/**
 * Googleカレンダーの予定あり時間帯の取得と、面談予定の登録・削除を担当する。
 * Google連携の認証とトークン更新はGoogleOAuthServiceへ委譲する。
 */
class GoogleCalendarService
{
    public function __construct(
        private readonly GoogleOAuthService $oauthService,
    ) {}

    /**
     * 指定期間の予定ありの時間帯を返す。
     *
     * @return list<array{start: Carbon, end: Carbon}>
     */
    public function busyPeriods(
        GoogleCredential $credential,
        Carbon $start,
        Carbon $end,
    ): array {

        $client = $this->oauthService->authenticatedClient($credential);

        $calendar = new Calendar($client);

        $request = new FreeBusyRequest([
            'timeMin' => $start->toRfc3339String(),
            'timeMax' => $end->toRfc3339String(),
            'items' => [
                ['id' => $credential->calendar_id],
            ],
        ]);

        $response = $calendar->freebusy->query($request);

        $calendars = $response->getCalendars();

        $calendarResult = $calendars[$credential->calendar_id] ?? null;

        if (! ($calendarResult instanceof FreeBusyCalendar)) {
            throw new RuntimeException('GoogleCalendarの情報の取得に失敗しました。');
        }

        if (! empty($calendarResult->getErrors())) {
            throw new RuntimeException('GoogleCalendarの情報の取得に失敗しました。');
        }

        $periods = [];

        foreach ($calendarResult->getBusy() as $period) {
            $periods[] = [
                'start' => Carbon::parse($period->getStart()),
                'end' => Carbon::parse($period->getEnd()),
            ];
        }

        return $periods;
    }

    public function createMeetingEvent(GoogleCredential $credential, Meeting $meeting): string
    {
        $client = $this->oauthService->authenticatedClient($credential);

        $calendar = new Calendar($client);
        $calendarId = $credential->calendar_id;

        $startDateTime = $meeting->scheduled_at;
        $endDateTime = $startDateTime->copy()->addHour();
        $meetingEvent = [
            'summary' => $meeting->topic,
            'description' => $meeting->meeting_url_snapshot,
            'start' => [
                'dateTime' => $startDateTime->toRfc3339String(),
                'timeZone' => 'Asia/Tokyo',
            ],
            'end' => [
                'dateTime' => $endDateTime->toRfc3339String(),
                'timeZone' => 'Asia/Tokyo',
            ],
        ];
        $createdEvent = new Event($meetingEvent);

        $event = $calendar->events->insert($calendarId, $createdEvent);

        $eventId = $event->getId();

        if (! is_string($eventId) || $eventId === '') {
            throw new RuntimeException('GoogleCalendarの登録に失敗しました。');
        }

        return $eventId;
    }

    public function deleteMeetingEvent(GoogleCredential $credential, Meeting $meeting): void
    {
        $eventId = $meeting->google_calendar_event_id;

        if (! is_string($eventId) || $eventId === '') {
            return;
        }

        $client = $this->oauthService->authenticatedClient($credential);
        $calendar = new Calendar($client);
        $calendarId = $credential->calendar_id;

        $calendar->events->delete($calendarId, $eventId);
    }
}
