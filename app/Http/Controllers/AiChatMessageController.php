<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\AiChatSendMessage\StoreRequest;
use App\Models\AiChatConversation;
use App\Services\AiChatTitleService;
use App\Services\AiChatUsageService;
use App\Services\GeminiService;
use App\Services\SendMessageService;
use Illuminate\Http\JsonResponse;

/**
 * AIChat相談の会話内に新たなメッセージを送信する Controller。受講生により利用される。
 * store: 会話内に新たなメッセージを送信(policy::storeで学習中の受講生でかつ会話のオーナーのみ認可)
 * 保存されたAIメッセージと会話タイトルをJSONで返す。
 **/
class AiChatMessageController extends Controller
{
    public function store(
        StoreRequest $request,
        AiChatConversation $conversation,
        SendMessageService $sendMessageService,
        GeminiService $geminiService,
        AiChatUsageService $aiChatUsageService,
        AiChatTitleService $aiChatTitleService
    ): JsonResponse {
        $this->authorize('store', $conversation);

        $content = $request->validated('content');

        $result = $sendMessageService
            ->sendMessage(
                $conversation,
                $content,
                $geminiService,
                $aiChatUsageService,
                $aiChatTitleService
            );

        return response()->json([
            'assistant_message' => $result['message'],
            'conversation' => [
                'title' => $result['title'] ?? $conversation->fresh()?->title,
            ],
        ]);
    }
}
