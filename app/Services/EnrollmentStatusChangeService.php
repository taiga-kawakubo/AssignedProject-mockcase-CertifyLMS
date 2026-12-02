<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\EnrollmentStatus;
use App\Models\Enrollment;
use App\Models\EnrollmentStatusLog;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * 受講登録の状態遷移を監査ログ（EnrollmentStatusLog）へ記録するService。
 *
 * 呼出側Actionがトランザクション内でrecordStatusChange()を呼ぶ前提。
 * 本Service自体はDB::transaction()を持たない。
 *
 * commit後に管理者ダッシュボードの集計キャッシュを削除する。
 */
final class EnrollmentStatusChangeService
{
    /**
     * @param Enrollment $enrollment 状態遷移する対象 Enrollment
     * @param ?EnrollmentStatus $fromStatus 遷移前ステータス(初回登録時のみ null、それ以降は必須)
     * @param EnrollmentStatus $toStatus 遷移後ステータス
     * @param ?User $changedBy 操作者(null はシステム自動 = Schedule Command 等)
     * @param ?string $reason 変更理由(任意、UI 表示用)
     */
    public function recordStatusChange(
        Enrollment $enrollment,
        ?EnrollmentStatus $fromStatus,
        EnrollmentStatus $toStatus,
        ?User $changedBy,
        ?string $reason = null,
    ): EnrollmentStatusLog {
        $log = $enrollment->statusLogs()->create([
            'from_status' => $fromStatus?->value,
            'to_status' => $toStatus->value,
            'changed_by_user_id' => $changedBy?->id,
            'changed_reason' => $reason,
            'changed_at' => now(),
        ]);

        DB::afterCommit(function () {
            Cache::forget(config('dashboard.admin_kpi_cache_key'));
            Cache::forget(config('dashboard.admin_completion_rate_cache_key'));
        });

        return $log;
    }
}
