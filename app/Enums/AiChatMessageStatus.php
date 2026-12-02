<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * AI相談のメッセージの状態（応答待ち・失敗・完了）を表す Enum。
 *
 * - 応答中: AIが応答している途中
 * - 失敗: AIによる回答の失敗
 * - 完了: AIによる回答が完了
 *
 * 関連: sendMessageService
 */
enum AiChatMessageStatus: string
{
    case Pending = 'pending';
    case Error = 'error';
    case Completed = 'completed';

    public function label(): string
    {
        return match ($this) {
            self::Pending => '応答中',
            self::Error => '失敗',
            self::Completed => '完了',
        };
    }
}
