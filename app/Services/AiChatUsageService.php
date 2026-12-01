<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AiChatDailyUsage;
use App\Models\User;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * 受講生ごとのAI相談の送信枠を、日本時間の送信日単位で管理する。
 *
 * 成功・失敗・処理中の枠を全会話で合算し、1日50枠を上限とする。
 */
class AiChatUsageService
{
    /**
     * 送信前に当日の枠を1件確保する。上限に達していればHTTP 429を返す。
     */
    public function reserve(User $user): AiChatDailyUsage
    {
        $usageDate = now('Asia/Tokyo')->toDateString();

        return DB::transaction(function () use ($user, $usageDate) {
            User::query()
                ->whereKey($user->id)
                ->lockForUpdate()
                ->firstOrFail();

            AiChatDailyUsage::firstOrCreate([
                'user_id' => $user->id,
                'usage_date' => $usageDate,
            ]);

            $usage = AiChatDailyUsage::query()
                ->where('user_id', $user->id)
                ->where('usage_date', $usageDate)
                ->lockForUpdate()
                ->firstOrFail();

            $usedSlots = $usage->success_count + $usage->failed_count + $usage->reserved_count;

            if ($usedSlots >= 50) {
                throw new HttpResponseException(
                    response()->json([
                        'message' => '本日の利用上限に達しました。明日 0:00 以降に再度ご利用ください。',
                    ], 429),
                );
            }

            $usage->increment('reserved_count');

            return $usage;
        });
    }

    /**
     * AI回答を保存したとき、確保済みの1枠を成功回数へ移す。
     */
    public function confirmSuccess(AiChatDailyUsage $usage): void
    {
        DB::transaction(function () use ($usage) {
            $lockedUsage = AiChatDailyUsage::query()
                ->whereKey($usage->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedUsage->reserved_count < 1) {
                throw new LogicException('確保された送信枠がありません。');
            }

            $lockedUsage->update([
                'success_count' => $lockedUsage->success_count + 1,
                'reserved_count' => $lockedUsage->reserved_count - 1,
            ]);
        });
    }

    /**
     * 回答の保存を確定できなかったとき、確保済みの1枠を失敗回数へ移す。
     */
    public function confirmFailure(AiChatDailyUsage $usage): void
    {
        DB::transaction(function () use ($usage) {
            $lockedUsage = AiChatDailyUsage::query()
                ->whereKey($usage->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedUsage->reserved_count < 1) {
                throw new LogicException('確保された送信枠がありません。');
            }

            $lockedUsage->update([
                'failed_count' => $lockedUsage->failed_count + 1,
                'reserved_count' => $lockedUsage->reserved_count - 1,
            ]);
        });
    }
}
