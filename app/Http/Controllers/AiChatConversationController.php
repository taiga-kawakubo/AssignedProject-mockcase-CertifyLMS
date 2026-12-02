<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\AiChat\StoreRequest;
use App\Http\Requests\AiChat\UpdateRequest;
use App\Models\AiChatConversation;
use App\Models\Section;
use App\Services\AiChatTitleService;
use App\Services\AiChatUsageService;
use App\Services\GeminiService;
use App\Services\SendMessageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * 受講生本人のAI相談の会話作成・表示・タイトル編集・削除を扱うController。
 *
 * indexでは既存の会話詳細へ移動し、会話がない場合は空状態の画面を表示する。
 * 教材からの相談では、本人と同じSectionに紐づく既存会話を再利用する。
 * 
 **/
class AiChatConversationController extends Controller
{
    public function index(Request $request): View|RedirectResponse
    {
        $this->authorize('viewAny', AiChatConversation::class);

        $user = $request->user();
        $conversation = $user
            ->aiChatConversations()
            ->first();

        if ($conversation === null) {
            return view('ai-chat.empty-state');
        }

        return redirect()
            ->route('ai-chat.conversations.show', $conversation);
    }

    public function store(
        StoreRequest $request,
        SendMessageService $sendMessageService,
        GeminiService $geminiService,
        AiChatUsageService $aiChatUsageService,
        AiChatTitleService $aiChatTitleService
    ): RedirectResponse|JsonResponse {
        $this->authorize('create', AiChatConversation::class);

        $content = $request->validated('message');

        $sectionId = $request->validated('section_id');

        if ($sectionId === null) {
            $conversation = AiChatConversation::create([
                'user_id' => $request->user()->id,
                'title' => '新しい相談',
            ]);
        } else {
            $section = Section::query()
                ->published()
                ->whereHas('chapter.part.certification', fn ($query) => $query->published())
                ->findOrFail($sectionId);
            $this->authorize('learning.section.view', $section);

            $conversation = $request->user()
                ->aiChatConversations()
                ->firstOrCreate(
                    ['section_id' => $sectionId],
                    ['title' => '新しい相談'],
                );
        }

        if (is_string($content) && trim($content) !== '') {
            $sendMessageService->sendMessage(
                $conversation,
                $content,
                $geminiService,
                $aiChatUsageService,
                $aiChatTitleService,
            );
        }

        if ($request->expectsJson()) {
            return response()->json([
                'conversation' => [
                    'id' => $conversation->id,
                ],
            ]);
        }

        return redirect()
            ->route('ai-chat.conversations.show', $conversation)
            ->with('success', '新しいChatを作成しました。');
    }

    public function show(Request $request, AiChatConversation $conversation): View|JsonResponse
    {
        $this->authorize('view', $conversation);

        if ($request->expectsJson()) {
            $messages = $conversation->messages()
                ->orderBy('created_at')
                ->orderBy('id')
                ->get();

            return response()->json(['messages' => $messages]);
        }

        return view('ai-chat.show', [
            'conversation' => $conversation,
        ]);
    }

    public function update(AiChatConversation $conversation, UpdateRequest $request): RedirectResponse
    {
        $this->authorize('update', $conversation);

        $validated = $request->validated();

        $conversation->update([
            'title' => $validated['title'],
            'title_manually_edited_at' => now(),
        ]);

        return redirect()
            ->route('ai-chat.conversations.show', $conversation)
            ->with('success', 'Chatのタイトルを更新しました。');
    }

    public function destroy(AiChatConversation $conversation): RedirectResponse
    {
        $this->authorize('delete', $conversation);

        $conversation->delete();

        return redirect()
            ->route('ai-chat.index')
            ->with('success', '会話を削除しました。');
    }
}
