<?php

declare(strict_types=1);

namespace App\UseCases\Meeting;

use App\Enums\MeetingStatus;
use App\Models\MeetingMemo;
use App\Exceptions\Mentoring\MeetingStatusTransitionException;
use App\Models\Meeting;
use Illuminate\Support\Facades\DB;


/**
 * 面談の状態を確認し、コーチの面談メモを作成または更新する。
 */
final class UpsertMemoAction
{
    public function __invoke(Meeting $meeting, string $body): void
    {
        DB::transaction(function () use ($meeting, $body) {
            if (! in_array($meeting->status, [MeetingStatus::Reserved, MeetingStatus::Completed], true)) {
                throw MeetingStatusTransitionException::forMemo();
            }

            $meetingMemo = MeetingMemo::updateOrCreate(
                ['meeting_id' => $meeting->id],
                ['body' => $body],
            );
        });
    }
}
