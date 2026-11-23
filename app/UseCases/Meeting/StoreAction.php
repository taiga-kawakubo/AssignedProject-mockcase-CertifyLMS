<?php

declare(strict_types=1);

namespace App\UseCases\Meeting;

use App\Enums\MeetingStatus;
use App\Enums\UserStatus;
use App\Exceptions\MeetingQuota\InsufficientMeetingQuotaException;
use App\Exceptions\Mentoring\MeetingNoAvailableCoachException;
use App\Models\Certification;
use App\Models\Enrollment;
use App\Models\Meeting;
use App\Models\User;
use App\Notifications\Auth\MeetingReservedNotification;
use App\Services\CoachMeetingLoadService;
use App\Services\GoogleCalendarService;
use App\Services\MeetingAvailabilityService;
use App\Services\MeetingQuotaService;
use App\UseCases\MeetingQuota\ConsumeQuotaAction;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * 面談を予約し、回数消費・通知・外部カレンダー連携を制御する。
 */
final class StoreAction
{
    public function __construct(
        private readonly MeetingAvailabilityService $availabilityService,
        private readonly CoachMeetingLoadService $coachLoadService,
        private readonly MeetingQuotaService $quotaService,
        private readonly ConsumeQuotaAction $consumeAction,
        private readonly GoogleCalendarService $googleCalendarService,
    ) {}

    /**
     * @param array{scheduled_at: string, topic: string} $validated
     */
    public function __invoke(Enrollment $enrollment, array $validated): Meeting
    {
        $scheduledAt = Carbon::parse($validated['scheduled_at']);
        $topic = $validated['topic'];
        $student = $enrollment->user;

        $meeting = DB::transaction(function () use (
            $enrollment,
            $student,
            $scheduledAt,
            $topic,
        ) {
            if ($this->quotaService->remaining($student) < 1) {
                throw new InsufficientMeetingQuotaException;
            }

            $this->availabilityService->validateSlot($enrollment->certification, $scheduledAt);

            $candidates = $this->findAvailableCoaches($enrollment->certification, $scheduledAt, $this->googleCalendarService);
            if ($candidates->isEmpty()) {
                throw new MeetingNoAvailableCoachException;
            }

            $coach = $this->coachLoadService->leastLoadedCoach($candidates);

            $lockedCoach = User::query()
                ->whereKey($coach->id)
                ->lockForUpdate()
                ->firstOrFail();

            $lockedCoachMeeting = Meeting::query()
                ->where('coach_id', $lockedCoach->id)
                ->where('scheduled_at', $scheduledAt)
                ->whereIn('status', [
                    MeetingStatus::Reserved->value,
                    MeetingStatus::Completed->value])
                ->lockForUpdate()
                ->first();

            if ($lockedCoachMeeting !== null) {
                throw new MeetingNoAvailableCoachException;
            }

            try {
                $meeting = Meeting::create([
                    'enrollment_id' => $enrollment->id,
                    'coach_id' => $coach->id,
                    'student_id' => $student->id,
                    'scheduled_at' => $scheduledAt,
                    'status' => MeetingStatus::Reserved->value,
                    'topic' => $topic,
                    'meeting_url_snapshot' => $coach->meeting_url,
                ]);
            } catch (UniqueConstraintViolationException $e) {
                // 同時刻に他受講生が先行予約した race condition: UNIQUE(coach_id, scheduled_at) で弾かれた
                throw new MeetingNoAvailableCoachException($e);
            }

            $transaction = ($this->consumeAction)($student, $meeting->id);
            $meeting->update(['meeting_quota_transaction_id' => $transaction->id]);

            return $meeting->fresh();
        });

        $recipient = $meeting->coach;

        if (
            $recipient !== null
            && $recipient->status === UserStatus::InProgress
        ) {
            $recipient->notify(
                new MeetingReservedNotification($meeting)
            );
        }

        // LMSで予約を確定した後にGoogleへ反映する。同期に失敗しても予約は維持する。
        try {
            $credential = $recipient->googleCredential;

            if ($credential !== null) {
                $eventId = $this->googleCalendarService->createMeetingEvent($credential, $meeting);
                $meeting->update(['google_calendar_event_id' => $eventId]);
            }
        } catch (\Throwable $e) {
            report($e);
        }

        return $meeting;
    }

    /**
     * 担当コーチ集合のうち、(1) 当該時刻に有効な availability 枠があり、
     * (2) 当該時刻に reserved / completed の Meeting を持たないコーチを抽出する。
     * Googleで予定の重複を確認できたコーチは除外し、未連携・照会失敗時はLMS側の条件で判定する。
     *
     * @return Collection<int, User>
     */
    private function findAvailableCoaches(
        Certification $certification,
        Carbon $scheduledAt,
        GoogleCalendarService $googleCalendarService
    ): Collection {
        $time = $scheduledAt->format('H:i:s');

        $coaches = $certification->coaches()
            ->whereHas('coachAvailabilities', function ($q) use ($scheduledAt, $time) {
                $q->where('day_of_week', $scheduledAt->dayOfWeek)
                    ->where('is_active', true)
                    ->where('start_time', '<=', $time)
                    ->where('end_time', '>', $time);
            })
            ->whereDoesntHave('meetingsAsCoach', function ($q) use ($scheduledAt) {
                $q->where('scheduled_at', $scheduledAt)
                    ->whereIn('status', [MeetingStatus::Reserved->value, MeetingStatus::Completed->value]);
            })
            ->with('googleCredential')
            ->get();

        $availableCoaches = collect();

        foreach ($coaches as $coach) {
            $credential = $coach->googleCredential;
            $overlapsGoogle = false;
            $meetingEnd = $scheduledAt->copy()->addHour();
            $busyPeriods = [];

            if ($credential !== null) {
                try {
                    $busyPeriods = $googleCalendarService->busyPeriods(
                        $credential,
                        $scheduledAt,
                        $meetingEnd,
                    );
                } catch (\Throwable $e) {
                    report($e);
                }

                // 面談の候補時間枠がGoogleCalendarの予定時間と重複していないか調べる。
                foreach ($busyPeriods as $period) {
                    $start = $period['start'];
                    $end = $period['end'];

                    if (
                        $scheduledAt->lt($end)
                        && $meetingEnd->gt($start)
                    ) {
                        $overlapsGoogle = true;
                        break;
                    }
                }
            }
            if (! $overlapsGoogle) {
                $availableCoaches->push($coach);
            }
        }

        return $availableCoaches;
    }
}
