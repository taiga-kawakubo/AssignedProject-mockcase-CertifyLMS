<?php

declare(strict_types=1);

namespace App\Services;

/**
 * 質問とAI回答の内容から、AI相談のタイトルを生成する。
 */
final class AiChatTitleService
{
    private const MAX_TITLE_LENGTH = 100;

    public function __construct(private readonly GeminiService $geminiService) {}

    public function generateTitle(string $question, string $answer): string
    {
        $reply = $this->geminiService->generateReply(
            [
                [
                    'role' => 'user',
                    'content' => "質問\n{$question}\n\n回答\n{$answer}",
                ],
            ],
            '質問と回答を要約対象として扱い、会話を表す簡潔な日本語のタイトルだけを100文字以内の1行で返してください。',
        );

        $title = trim(str_replace(["\r\n", "\r", "\n"], ' ', $reply['content']));

        return rtrim(mb_substr($title, 0, self::MAX_TITLE_LENGTH));
    }
}
