<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 受講登録に対してコーチ・管理者が記録する内部メモ。
 * 受講生向けの情報とは分離し、削除時は物理削除する。
 *
 * 関連: Enrollment(対象の受講登録) / User(作成者)
 */

class EnrollmentNote extends Model
{
    use HasFactory;
    use HasUlids;

    protected $fillable = [
        'enrollment_id',
        'user_id',
        'body',
    ];

    /**
     * @return BelongsTo<Enrollment, $this>
     */
    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(Enrollment::class);
    }

    /**
     * 作成者が退会しても、メモの作成者情報を参照できるようにする。
     *
     * @return BelongsTo<User, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id')->withTrashed();
    }
}
