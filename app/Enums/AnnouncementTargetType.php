<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * 管理者のお知らせの配信対象種別を表すEnum。
 * 全受講生・指定資格の受講生・指定ユーザーの3種類を扱う。
 */

enum AnnouncementTargetType: string
{
    case AllStudents = 'all_students';
    case Certification = 'certification';
    case User = 'user';

    public function label(): string
    {
        return match ($this) {
            self::AllStudents => '全受講生',
            self::Certification => '指定した資格の受講生',
            self::User => '指定した受講生',
        };
    }
}
