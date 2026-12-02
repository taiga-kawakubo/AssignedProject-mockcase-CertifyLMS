<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 日本時間の送信日ごとに、受講生のAI相談の利用実績を表すModel。
 *
 * 1ユーザー・1送信日につき1行を保持し、全会話の利用を合算する。
 * success_countは回答のDB保存に成功した回数、failed_countは失敗した送信回数、reserved_countは処理中の送信枠数を表す。
 * 会話から独立した実績として保持し、会話削除後も当日の利用回数を管理する。
 *
 * 関連モデル：User（利用者）
 */
class AiChatDailyUsage extends Model
{
    use HasUlids;

    /**
     * usage_dateには、送信開始時に日本時間で確定した日付を指定する。
     */
    protected $fillable = [
        'user_id',
        'usage_date',
        'success_count',
        'failed_count',
        'reserved_count',
    ];

    protected $casts = [
        'usage_date' => 'date',
        'success_count' => 'integer',
        'failed_count' => 'integer',
        'reserved_count' => 'integer',
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
