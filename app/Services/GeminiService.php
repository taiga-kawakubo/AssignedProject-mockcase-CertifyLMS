<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\AiChat\GeminiApiKeyNotConfiguredException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * 会話履歴と学習の文脈をGeminiへ送り、応答を検証する。
 *
 * 回答本文、モデル名、入出力トークン数、API通信にかかった時間を返す。
 *
 * @see SendMessageService
 */
class GeminiService
{
    public function generateReply(array $messages, string $context): array
    {
        $apiKey = config('services.gemini.gemini_api_key');

        if (! is_string($apiKey) || trim($apiKey) === '') {
            throw new GeminiApiKeyNotConfiguredException('Gemini APIキーが設定されていません。');
        }

        $contents = [];

        foreach ($messages as $message) {
            $contents[] = [
                'role' => $message['role'] === 'assistant' ? 'model' : 'user',
                'parts' => [
                    ['text' => $message['content']],
                ],
            ];
        }

        $payload = [
            'contents' => $contents,
        ];

        if (trim($context) !== '') {
            $payload['systemInstruction'] = [
                'parts' => [
                    ['text' => $context],
                ],
            ];
        }

        $model = config('services.gemini.model');

        if (! is_string($model) || trim($model) === '') {
            throw new RuntimeException('GeminiのModel名が設定されていません');
        }

        $url = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent";

        $startedAt = hrtime(true);

        $response = Http::asJson()
            ->acceptJson()
            ->withHeaders([
                'x-goog-api-key' => $apiKey,
            ])
            ->connectTimeout(3)
            ->timeout(30)
            ->post($url, $payload);

        $responseTimeMs = (int) round(
            (hrtime(true) - $startedAt) / 1_000_000
        );

        $response->throw();

        $data = $response->json();

        if (! is_array($data)) {
            throw new RuntimeException('Geminiの応答形式が不正です。');
        }

        $parts = $data['candidates'][0]['content']['parts'] ?? null;

        if (! is_array($parts) || $parts === []) {
            throw new RuntimeException('Geminiの回答が存在しません。');
        }

        $sentence = '';

        foreach ($parts as $part) {
            if (! is_array($part)) {
                throw new RuntimeException('Geminiの回答形式が不正です。');
            }

            $content = $part['text'] ?? null;

            if (is_string($content)) {
                $sentence .= $content;
            }
        }
        if (trim($sentence) === '') {
            throw new RuntimeException('Geminiの回答文が空です。');
        }

        return [
            'content' => $sentence,
            'model' => $model,
            'input_tokens' => $data['usageMetadata']['promptTokenCount'] ?? null,
            'output_tokens' => $data['usageMetadata']['candidatesTokenCount'] ?? null,
            'response_time_ms' => $responseTimeMs,
        ];
    }
}
