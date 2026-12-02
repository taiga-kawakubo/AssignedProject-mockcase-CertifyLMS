<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\PaymentStatus;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 追加面談パックの購入記録。決済完了だけでなく、保留・失敗の状態も保持する。
 *
 * amountは購入金額(円)、quantityは購入した面談回数を表す。
 * パック変更後も購入時点の条件を保持する。
 *
 * 関連: User(購入者) / MeetingPack(購入したパック)
 */
class Payment extends Model
{
    use HasUlids;

    protected $fillable = [
        'user_id',
        'meeting_pack_id',
        'status',
        'amount',
        'quantity',
        'stripe_checkout_session_id',
        'paid_at',
    ];

    protected $casts = [
        'status' => PaymentStatus::class,
        'amount' => 'integer',
        'quantity' => 'integer',
        'paid_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<MeetingPack, $this>
     */
    public function meetingPack(): BelongsTo
    {
        return $this->belongsTo(MeetingPack::class);
    }
}
