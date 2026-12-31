<?php

declare(strict_types=1);

namespace Tests\Feature\Http\AiChat;

use App\Enums\AiChatMessageStatus;
use App\Http\Controllers\AiChatMessageController;
use App\Models\AiChatConversation;
use App\Models\User;
use App\Services\AiChatTitleService;
use App\Services\GeminiService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Mockery;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * AI相談のメッセージ送信を検証するFeatureテスト。
 *
 * AIがタイトルを生成している間に受講生が手動で変更した場合、
 * 手動タイトルがDBに残り、送信レスポンスにも含まれることを確認する。
 */
#[Group('external-api')]
class SendMessageTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_preserves_and_returns_the_manual_title_when_edited_during_generation(): void
    {
        // Arrange
        config(['ai-chat.auto_title_enabled' => true]);
        Route::middleware(['web', 'auth'])->post(
            '/test/ai-chat/conversations/{conversation}/messages',
            [AiChatMessageController::class, 'store'],
        );

        $student = User::factory()->student()->inProgress()->create();
        $conversation = AiChatConversation::create([
            'user_id' => $student->id,
            'title' => '新しい相談',
        ]);
        $manualTitle = '二進数の復習';
        $answer = '0と1で数を表します。';
        $geminiService = Mockery::mock(GeminiService::class);
        $geminiService->shouldReceive('generateReply')->once()->andReturn([
            'content' => $answer,
            'model' => 'test-gemini-model',
            'input_tokens' => 12,
            'output_tokens' => 5,
            'response_time_ms' => 25,
        ]);
        $this->instance(GeminiService::class, $geminiService);

        $titleGeminiService = Mockery::mock(GeminiService::class);
        $titleGeminiService->shouldReceive('generateReply')
            ->once()
            ->andReturnUsing(function () use ($conversation, $manualTitle): array {
                $conversation->fresh()->update([
                    'title' => $manualTitle,
                    'title_manually_edited_at' => now(),
                ]);

                return ['content' => '二進数の基本'];
            });
        $this->instance(AiChatTitleService::class, new AiChatTitleService($titleGeminiService));

        // Act
        $response = $this->actingAs($student)->postJson(
            "/test/ai-chat/conversations/{$conversation->id}/messages",
            ['content' => '二進数を教えてください。'],
        );

        // Assert
        $response->assertOk()
            ->assertJsonPath('conversation.title', $manualTitle)
            ->assertJsonPath('assistant_message.content', $answer)
            ->assertJsonPath('assistant_message.status', AiChatMessageStatus::Completed->value);
        $this->assertDatabaseHas('ai_chat_conversations', [
            'id' => $conversation->id,
            'title' => $manualTitle,
        ]);
        $this->assertNotNull($conversation->fresh()->title_manually_edited_at);
    }
}
