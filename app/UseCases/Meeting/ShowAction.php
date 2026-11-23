<?php

declare(strict_types=1);

namespace App\UseCases\Meeting;

use App\Models\Meeting;

/**
 * 面談詳細に必要な関連データを取得する。
 */
final class ShowAction
{
    public function __invoke(Meeting $meeting): Meeting
    {
        $meeting->loadMissing([
            'enrollment.certification',
            'coach',
            'student',
            'canceledBy',
            'meetingMemo',
        ]);

        return $meeting;
    }
}
