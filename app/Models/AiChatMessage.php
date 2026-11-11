<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\AiChatMessageRole;
use App\Enums\AiChatMessageStatus;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * AI相談の会話内にある1件の質問・回答を表すModel。
 *
 * roleは発言者、statusは処理状態を表し、それぞれEnumへ変換する。
 * AI応答のモデル名、トークン数、通信時間は運用観測用の内部記録として保持する。
 *
 * 関連モデル:AiChatConversation（所属する会話）
 */
class AiChatMessage extends Model
{
    use HasFactory, HasUlids;

    protected $fillable = [
        'ai_chat_conversation_id',
        'role',
        'content',
        'status',
        'model',
        'input_tokens',
        'output_tokens',
        'response_time_ms',
    ];

    /**
     * 運用メタデータをモデルの配列・JSON出力から除外する。
     * アプリ内部ではモデルのプロパティとして読み取れる。
     */
    protected $hidden = [
        'model',
        'input_tokens',
        'output_tokens',
        'response_time_ms',
    ];

    protected $casts = [
        'role' => AiChatMessageRole::class,
        'status' => AiChatMessageStatus::class,
        'input_tokens' => 'integer',
        'output_tokens' => 'integer',
        'response_time_ms' => 'integer',
    ];

    /**
     * @return BelongsTo<AiChatConversation, $this>
     */
    public function aiChatConversation(): BelongsTo
    {
        return $this->belongsTo(AiChatConversation::class);
    }
}
