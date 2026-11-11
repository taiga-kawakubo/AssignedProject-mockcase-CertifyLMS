<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * AI相談のメッセージの発言者（受講生・AI）を表す Enum。
 *
 * - 受講生: AIに質問する受講生
 * - AI: 受講生からの質問に回答するAI
 *
 * 関連: sendMessageService
 */
enum AiChatMessageRole: string
{
    case User = 'user';
    case Assistant = 'assistant';

    public function label(): string
    {
        return match ($this) {
            self::User => '受講生',
            self::Assistant => 'AI',
        };
    }
}
