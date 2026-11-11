<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * 受講生が所有するAI相談の会話を表すModel。
 *
 * タイトルと相談元のSectionを保持し、会話内の質問・回答をAiChatMessageで管理する。
 * 教材に紐づかない会話ではsection_idをnullとする。
 *
 * 関連モデル：User（所有者）、Section（相談元の節）、AiChatMessage（発言履歴）、Enrollment（受講登録）。
 */
class AiChatConversation extends Model
{
    use HasFactory, HasUlids;

    protected $fillable = [
        'user_id',
        'title',
        'last_message_at',
        'enrollment_id',
        'section_id',
        'title_manually_edited_at',
    ];

    protected $casts = [
        'last_message_at' => 'datetime',
        'title_manually_edited_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return HasMany<AiChatMessage, $this>
     */
    public function messages(): HasMany
    {
        return $this->hasMany(AiChatMessage::class);
    }

    /**
     * @return BelongsTo<Section, $this>
     */
    public function section(): BelongsTo
    {
        return $this->belongsTo(Section::class, 'section_id');
    }

    /**
     * @return BelongsTo<Enrollment, $this>
     */
    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(Enrollment::class, 'enrollment_id');
    }
}
