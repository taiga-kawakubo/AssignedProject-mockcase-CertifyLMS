<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\AiChatMessageRole;
use App\Enums\AiChatMessageStatus;
use App\Enums\EnrollmentStatus;
use App\Exceptions\AiChat\GeminiApiKeyNotConfiguredException;
use App\Http\Controllers\AiChatMessageController;
use App\Models\AiChatConversation;
use App\Models\AiChatMessage;
use Illuminate\Support\Facades\DB;

/**
 * 受講生の質問を保存し、直近の会話履歴と学習の文脈をGeminiServiceへ送る。
 *
 * 成功時は回答と運用メタデータを保存する。
 * 失敗時は質問を残し、失敗状態のメッセージを保存する。
 * 会話の最初の完了済みAI回答を保存した後、タイトルを自動生成する。
 * 保存したAIメッセージと、新たに保存したタイトルを返す。
 *
 * @see AiChatMessageController
 */
class SendMessageService
{
    /**
     * @return array{message: AiChatMessage, title: string|null} titleは新たに保存したタイトル。更新がなければnull。
     */
    public function sendMessage(
        AiChatConversation $conversation,
        string $content,
        GeminiService $geminiService,
        AiChatUsageService $aiChatUsageService,
        AiChatTitleService $aiChatTitleService
    ): array {
        $user = $conversation->user;
        $usage = $aiChatUsageService->reserve($user);
        $confirmed = false;

        try {
            $userMessage = $conversation->messages()->create([
                'role' => AiChatMessageRole::User,
                'content' => $content,
                'status' => AiChatMessageStatus::Completed,
            ]);

            $conversation->update([
                'last_message_at' => $userMessage->created_at,
            ]);

            $aiChatmessages = $conversation->messages()
                ->where('status', AiChatMessageStatus::Completed)
                ->latest()
                ->limit(11)
                ->orderByDesc('id')
                ->get()
                ->reverse();

            $messages = [];

            foreach ($aiChatmessages as $aiChatmessage) {
                $messages[] = [
                    'role' => $aiChatmessage->role->value,
                    'content' => $aiChatmessage->content,
                ];
            }

            $section = $conversation->section;
            if ($section !== null) {
                $sectionTitle = $section->title;
                $chapterTitle = $section->chapter->title;
                $partTitle = $section->chapter->part->title;
                $certificationName = $section->chapter->part->certification->name;

                $context = "対象資格は{$certificationName}です。\n"
                    ."現在の学習箇所は、{$partTitle} ＞ {$chapterTitle} ＞ {$sectionTitle}です。";
            } else {
                $user = $conversation->user;
                $learningEnrollments = $user
                    ->enrollments()
                    ->where('status', EnrollmentStatus::Learning)
                    ->with('certification')
                    ->get();

                $certificationNames = [];
                foreach ($learningEnrollments as $enrollment) {
                    $certificationNames[] = $enrollment->certification->name;
                }

                $certification = implode(', ', $certificationNames);

                if ($certification !== '') {
                    $context = "受講生の学習中の資格は、{$certification}です。";
                } else {
                    $context = '';
                }
            }

            try {
                $reply = $geminiService->generateReply($messages, $context);

            } catch (\Throwable $e) {
                report($e);

                $errorContent = $e instanceof GeminiApiKeyNotConfiguredException
                    ? '送信に失敗しました。'
                    : '回答を取得できませんでした。もう一度お試しください。';

                $errorMessage = $conversation->messages()->create([
                    'role' => AiChatMessageRole::Assistant,
                    'content' => $errorContent,
                    'status' => AiChatMessageStatus::Error,
                ]);

                return [
                    'message' => $errorMessage,
                    'title' => null,
                ];
            }

            $hasCompletedReply = $conversation->messages()
                ->where('role', AiChatMessageRole::Assistant)
                ->where('status', AiChatMessageStatus::Completed)
                ->exists();

            DB::transaction(function () use (
                $conversation,
                $aiChatUsageService,
                $usage,
                $reply,
                &$assistantMessage) {

                $assistantMessage = $conversation->messages()->create([
                    'role' => AiChatMessageRole::Assistant,
                    'content' => $reply['content'],
                    'status' => AiChatMessageStatus::Completed,
                    'model' => $reply['model'],
                    'input_tokens' => $reply['input_tokens'],
                    'output_tokens' => $reply['output_tokens'],
                    'response_time_ms' => $reply['response_time_ms'],
                ]);

                // 相談履歴の並び順に使う最終メッセージ日時を更新する。
                $conversation->update([
                    'last_message_at' => $assistantMessage->created_at,
                ]);

                $aiChatUsageService->confirmSuccess($usage);
            });

            $confirmed = true;

            // タイトル生成に失敗しても回答を返せるよう、回答の保存を先に確定する。
            $assistantTitle = null;
            try {
                if ($hasCompletedReply === false
                    && config('ai-chat.auto_title_enabled') === true
                    && $conversation->title_manually_edited_at === null
                ) {
                    $question = $content;
                    $answer = $reply['content'];

                    $generatedTitle = $aiChatTitleService
                        ->generateTitle($question, $answer);

                    $updatedCount = AiChatConversation::query()
                        ->whereKey($conversation->getKey())
                        ->whereNull('title_manually_edited_at')
                        ->update([
                            'title' => $generatedTitle,
                        ]);

                    if ($updatedCount === 1) {
                        $assistantTitle = $generatedTitle;
                    }
                }
            } catch (\throwable $e) {
                report($e);
            }

            return [
                'message' => $assistantMessage,
                'title' => $assistantTitle,
            ];

        } finally {
            if (! $confirmed) {
                $aiChatUsageService->confirmFailure($usage);
            }
        }
    }
}
