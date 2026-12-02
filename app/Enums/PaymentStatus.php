<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * 追加面談パックの購入ごとの決済状態。
 *
 * Pending は決済結果の確定待ち、Failed は決済が成立しなかった状態を表す。
 * Succeeded は支払いを確認し、面談回数の加算まで完了した状態を表す。
 * Failed は支払いを確認し、失敗した状態を表す。
 * Refunded は管理者向けの購入履歴で返金済みを表示するための状態。
 */
enum PaymentStatus: string
{
    case Succeeded = 'succeeded';
    case Pending = 'pending';
    case Failed = 'failed';
    case Refunded = 'refunded';

    public function label(): string
    {
        return match ($this) {
            self::Succeeded => '完了',
            self::Pending => '保留',
            self::Failed => '失敗',
            self::Refunded => '返金済み',
        };
    }
}
