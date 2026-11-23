<?php

declare(strict_types=1);

namespace App\UseCases\Meeting;

use App\Enums\MeetingStatus;
use App\Enums\UserStatus;
use App\Exceptions\Mentoring\MeetingStatusTransitionException;
use App\Exceptions\Mentoring\MeetingAlreadyStartedException;
use App\Models\Meeting;
use App\Models\User;
use App\Notifications\Auth\MeetingCanceledNotification;
use App\Services\GoogleCalendarService;
use App\UseCases\MeetingQuota\RefundQuotaAction;
use Illuminate\Support\Facades\DB;


/**
 * 面談をキャンセルし、回数返却・通知・外部カレンダー連携を制御する。
 */
final class CancelAction
{
    public function __construct(
        private readonly RefundQuotaAction $refundAction,
        private readonly GoogleCalendarService $googleCalendarService,
    ) {}

    public function __invoke(Meeting $meeting, User $actor): void
    {
        DB::transaction(function () use ($meeting, $actor) {
            $locked = Meeting::query()->whereKey($meeting->id)->lockForUpdate()->first();
            if ($locked === null || $locked->status !== MeetingStatus::Reserved) {
                throw MeetingStatusTransitionException::forCancel();
            }

            if ($locked->scheduled_at->lessThanOrEqualTo(now())) {
                throw new MeetingAlreadyStartedException;
            }

            $locked->update([
                'status' => MeetingStatus::Canceled->value,
                'canceled_by_user_id' => $actor->id,
                'canceled_at' => now(),
            ]);

            ($this->refundAction)($locked->student, $locked->id);
        });

        $meeting->refresh();

        $recipient = $actor->id === $meeting->student_id
            ? $meeting->coach
            : $meeting->student;

        if (
            $recipient !== null
            && $recipient->status === UserStatus::InProgress
        ) {
            $recipient->notify(
                new MeetingCanceledNotification($meeting)
            );
        }

        // LMSで取消を確定した後にGoogleへ反映する。同期に失敗しても取消は維持する。
        try {
            $coach = $meeting->coach;
            $credential = $coach?->googleCredential;

            if ($credential !== null) {
                $this->googleCalendarService->deleteMeetingEvent($credential, $meeting);
                $meeting->update(['google_calendar_event_id' => null]);
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
