<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Enums\AiChatMessageRole;
use App\Enums\AiChatMessageStatus;
use App\Models\AiChatConversation;
use App\Models\AiChatDailyUsage;
use App\Models\Certification;
use App\Models\Chapter;
use App\Models\Enrollment;
use App\Models\Part;
use App\Models\Section;
use App\Models\User;
use App\Services\AiChatTitleService;
use App\Services\AiChatUsageService;
use App\Services\GeminiService;
use App\Services\SendMessageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Mockery;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\TestCase;

class SendMessageServiceTest extends TestCase
{
    use RefreshDatabase;

    #[Group('external-api')]
    public function test_it_saves_reply_metadata_and_returns_integer_values(): void
    {
        // Arrange
        $student = User::factory()->student()->inProgress()->create();
        $conversation = AiChatConversation::create([
            'user_id' => $student->id,
            'title' => 'テスト用の相談',
        ]);
        $content = '二進数を教えてください。';
        $geminiService = Mockery::mock(GeminiService::class);
        $geminiService->shouldReceive('generateReply')
            ->once()
            ->with([['role' => 'user', 'content' => $content]], '')
            ->andReturn([
                'content' => '0と1で数を表します。',
                'model' => 'test-gemini-model',
                'input_tokens' => 12,
                'output_tokens' => 5,
                'response_time_ms' => 25,
            ]);
        $service = new SendMessageService;

        // Act
        $message = $service->sendMessage(
            $conversation,
            $content,
            $geminiService,
            new AiChatUsageService,
            $this->titleServiceForUnrelatedTests(),
        )['message'];
        $storedMessage = $message->fresh();

        // Assert
        $this->assertDatabaseHas('ai_chat_messages', [
            'id' => $message->id,
            'ai_chat_conversation_id' => $conversation->id,
            'role' => AiChatMessageRole::Assistant->value,
            'content' => '0と1で数を表します。',
            'status' => AiChatMessageStatus::Completed->value,
            'model' => 'test-gemini-model',
            'input_tokens' => 12,
            'output_tokens' => 5,
            'response_time_ms' => 25,
        ]);
        $this->assertSame('test-gemini-model', $storedMessage->model);
        $this->assertSame(12, $storedMessage->input_tokens);
        $this->assertSame(5, $storedMessage->output_tokens);
        $this->assertSame(25, $storedMessage->response_time_ms);
        $this->assertDatabaseHas('ai_chat_messages', [
            'ai_chat_conversation_id' => $conversation->id,
            'role' => AiChatMessageRole::User->value,
            'content' => $content,
            'status' => AiChatMessageStatus::Completed->value,
            'model' => null,
            'input_tokens' => null,
            'output_tokens' => null,
            'response_time_ms' => null,
        ]);
        $this->assertDatabaseCount('ai_chat_messages', 2);
    }

    #[Group('external-api')]
    public function test_it_saves_a_title_only_for_the_first_completed_reply(): void
    {
        // Arrange
        $student = User::factory()->student()->inProgress()->create();
        $conversation = AiChatConversation::create([
            'user_id' => $student->id,
            'title' => '新しい相談',
        ]);
        $question = '二進数を教えてください。';
        $answer = '0と1で数を表します。';
        $title = '二進数の基本';
        $geminiService = Mockery::mock(GeminiService::class);
        $geminiService->shouldReceive('generateReply')->twice()->andReturn([
            'content' => $answer,
            'model' => 'test-gemini-model',
            'input_tokens' => 12,
            'output_tokens' => 5,
            'response_time_ms' => 25,
        ]);
        $titleGeminiService = Mockery::mock(GeminiService::class);
        $titleGeminiService->shouldReceive('generateReply')
            ->once()
            ->andReturnUsing(function (array $messages, string $context) use ($conversation, $question, $answer, $title): array {
                $this->assertStringContainsString($question, $messages[0]['content']);
                $this->assertStringContainsString($answer, $messages[0]['content']);
                $this->assertDatabaseHas('ai_chat_messages', [
                    'ai_chat_conversation_id' => $conversation->id,
                    'role' => AiChatMessageRole::Assistant->value,
                    'status' => AiChatMessageStatus::Completed->value,
                    'content' => $answer,
                ]);

                return ['content' => $title];
            });
        $titleService = new AiChatTitleService($titleGeminiService);
        $usageService = new AiChatUsageService;
        $service = new SendMessageService;

        // Act
        $first = $service->sendMessage($conversation, $question, $geminiService, $usageService, $titleService);
        $second = $service->sendMessage($conversation, 'もう少し詳しく教えてください。', $geminiService, $usageService, $titleService);

        // Assert
        $this->assertSame($title, $first['title']);
        $this->assertNull($second['title']);
        $this->assertDatabaseHas('ai_chat_conversations', [
            'id' => $conversation->id,
            'title' => $title,
        ]);
    }

    #[Group('external-api')]
    public function test_it_skips_title_generation_when_the_title_was_manually_edited(): void
    {
        // Arrange
        config(['ai-chat.auto_title_enabled' => true]);
        $student = User::factory()->student()->inProgress()->create();
        $manualTitle = '受講生が付けたタイトル';
        $conversation = AiChatConversation::create([
            'user_id' => $student->id,
            'title' => $manualTitle,
            'title_manually_edited_at' => now(),
        ])->refresh();
        $geminiService = Mockery::mock(GeminiService::class);
        $geminiService->shouldReceive('generateReply')->once()->andReturn([
            'content' => '0と1で数を表します。',
            'model' => 'test-gemini-model',
            'input_tokens' => 12,
            'output_tokens' => 5,
            'response_time_ms' => 25,
        ]);
        $titleGeminiService = Mockery::mock(GeminiService::class);
        $titleGeminiService->shouldNotReceive('generateReply');
        $service = new SendMessageService;

        // Act
        $result = $service->sendMessage(
            $conversation,
            '二進数を教えてください。',
            $geminiService,
            new AiChatUsageService,
            new AiChatTitleService($titleGeminiService),
        );

        // Assert
        $this->assertNull($result['title']);
        $this->assertDatabaseHas('ai_chat_messages', [
            'id' => $result['message']->id,
            'role' => AiChatMessageRole::Assistant->value,
            'status' => AiChatMessageStatus::Completed->value,
        ]);
        $this->assertSame($manualTitle, $conversation->fresh()->title);
    }

    #[Group('external-api')]
    public function test_it_returns_the_saved_reply_when_title_generation_fails(): void
    {
        // Arrange
        $student = User::factory()->student()->inProgress()->create();
        $conversation = AiChatConversation::create([
            'user_id' => $student->id,
            'title' => '新しい相談',
        ]);
        $geminiService = Mockery::mock(GeminiService::class);
        $geminiService->shouldReceive('generateReply')->once()->andReturn([
            'content' => '0と1で数を表します。',
            'model' => 'test-gemini-model',
            'input_tokens' => 12,
            'output_tokens' => 5,
            'response_time_ms' => 25,
        ]);
        $titleGeminiService = Mockery::mock(GeminiService::class);
        $titleGeminiService->shouldReceive('generateReply')
            ->once()
            ->andThrow(new RuntimeException('テスト用のタイトル生成エラー'));
        $service = new SendMessageService;

        // Act
        $result = $service->sendMessage(
            $conversation,
            '二進数を教えてください。',
            $geminiService,
            new AiChatUsageService,
            new AiChatTitleService($titleGeminiService),
        );

        // Assert
        $this->assertNull($result['title']);
        $this->assertDatabaseHas('ai_chat_messages', [
            'id' => $result['message']->id,
            'status' => AiChatMessageStatus::Completed->value,
        ]);
        $this->assertSame('新しい相談', $conversation->fresh()->title);
    }

    public function test_reply_metadata_is_hidden_from_array_and_json_output(): void
    {
        // Arrange
        $student = User::factory()->student()->inProgress()->create();
        $conversation = AiChatConversation::create([
            'user_id' => $student->id,
            'title' => 'テスト用の相談',
        ]);
        $message = $conversation->messages()->create([
            'role' => AiChatMessageRole::Assistant,
            'content' => 'テスト用の回答',
            'status' => AiChatMessageStatus::Completed,
            'model' => 'test-gemini-model',
            'input_tokens' => 12,
            'output_tokens' => 5,
            'response_time_ms' => 25,
        ])->fresh();

        // Act
        $array = $message->toArray();
        $json = json_decode($message->toJson(), true, 512, JSON_THROW_ON_ERROR);

        // Assert
        $this->assertArrayNotHasKey('model', $array);
        $this->assertArrayNotHasKey('input_tokens', $array);
        $this->assertArrayNotHasKey('output_tokens', $array);
        $this->assertArrayNotHasKey('response_time_ms', $array);
        $this->assertArrayNotHasKey('model', $json);
        $this->assertArrayNotHasKey('input_tokens', $json);
        $this->assertArrayNotHasKey('output_tokens', $json);
        $this->assertArrayNotHasKey('response_time_ms', $json);
        $this->assertSame('テスト用の回答', $array['content']);
        $this->assertSame('テスト用の回答', $json['content']);
        $this->assertSame('test-gemini-model', $message->model);
        $this->assertSame(12, $message->input_tokens);
    }

    #[Group('external-api')]
    public function test_it_returns_a_failure_notice_when_the_gemini_api_key_is_missing(): void
    {
        // Arrange
        config(['services.gemini.gemini_api_key' => '']);
        Http::fake();

        $student = User::factory()->student()->inProgress()->create();
        $conversation = AiChatConversation::create([
            'user_id' => $student->id,
            'title' => 'テスト用の相談',
        ]);
        $service = new SendMessageService;

        // Act
        $message = $service->sendMessage(
            $conversation,
            '二進数を教えてください。',
            new GeminiService,
            new AiChatUsageService,
            $this->titleServiceForUnrelatedTests(),
        )['message'];

        // Assert
        $this->assertSame(AiChatMessageStatus::Error, $message->status);
        $this->assertSame(
            '送信に失敗しました。',
            $message->content,
        );
        Http::assertNothingSent();
    }

    #[Group('external-api')]
    public function test_it_preserves_the_question_and_saves_an_error_without_metadata_when_generation_fails(): void
    {
        // Arrange
        $student = User::factory()->student()->inProgress()->create();
        $conversation = AiChatConversation::create([
            'user_id' => $student->id,
            'title' => 'テスト用の相談',
        ]);
        $content = '二進数を教えてください。';
        $geminiService = Mockery::mock(GeminiService::class);
        $geminiService->shouldReceive('generateReply')
            ->once()
            ->with([['role' => 'user', 'content' => $content]], '')
            ->andThrow(new RuntimeException('テスト用のAPIエラー'));
        $service = new SendMessageService;

        // Act
        $message = $service->sendMessage(
            $conversation,
            $content,
            $geminiService,
            new AiChatUsageService,
            $this->titleServiceForUnrelatedTests(),
        )['message'];

        // Assert
        $this->assertSame(AiChatMessageStatus::Error, $message->status);
        $this->assertDatabaseHas('ai_chat_messages', [
            'id' => $message->id,
            'ai_chat_conversation_id' => $conversation->id,
            'role' => AiChatMessageRole::Assistant->value,
            'content' => '回答を取得できませんでした。もう一度お試しください。',
            'status' => AiChatMessageStatus::Error->value,
            'model' => null,
            'input_tokens' => null,
            'output_tokens' => null,
            'response_time_ms' => null,
        ]);
        $this->assertDatabaseHas('ai_chat_messages', [
            'ai_chat_conversation_id' => $conversation->id,
            'role' => AiChatMessageRole::User->value,
            'content' => $content,
            'status' => AiChatMessageStatus::Completed->value,
            'model' => null,
            'input_tokens' => null,
            'output_tokens' => null,
            'response_time_ms' => null,
        ]);
        $this->assertDatabaseCount('ai_chat_messages', 2);
    }

    #[Group('external-api')]
    public function test_it_saves_a_successful_reply_when_token_counts_are_unavailable(): void
    {
        // Arrange
        $student = User::factory()->student()->inProgress()->create();
        $conversation = AiChatConversation::create([
            'user_id' => $student->id,
            'title' => 'テスト用の相談',
        ]);
        $content = '二進数を教えてください。';
        $geminiService = Mockery::mock(GeminiService::class);
        $geminiService->shouldReceive('generateReply')
            ->once()
            ->with([['role' => 'user', 'content' => $content]], '')
            ->andReturn([
                'content' => '0と1で数を表します。',
                'model' => 'test-gemini-model',
                'input_tokens' => null,
                'output_tokens' => null,
                'response_time_ms' => 0,
            ]);
        $service = new SendMessageService;

        // Act
        $message = $service->sendMessage(
            $conversation,
            $content,
            $geminiService,
            new AiChatUsageService,
            $this->titleServiceForUnrelatedTests(),
        )['message'];
        $storedMessage = $message->fresh();

        // Assert
        $this->assertDatabaseHas('ai_chat_messages', [
            'id' => $message->id,
            'status' => AiChatMessageStatus::Completed->value,
            'model' => 'test-gemini-model',
            'input_tokens' => null,
            'output_tokens' => null,
            'response_time_ms' => 0,
        ]);
        $this->assertNull($storedMessage->input_tokens);
        $this->assertNull($storedMessage->output_tokens);
        $this->assertSame(0, $storedMessage->response_time_ms);
    }

    #[Group('external-api')]
    public function test_it_sends_only_the_latest_eleven_completed_messages_in_chronological_order(): void
    {
        // Arrange
        $now = now()->startOfSecond();
        $this->travelTo($now);
        $student = User::factory()->student()->inProgress()->create();
        $conversation = AiChatConversation::create([
            'user_id' => $student->id,
            'title' => '履歴の相談',
        ]);
        for ($index = 12; $index >= 1; $index--) {
            $conversation->messages()->make([
                'role' => $index % 2 === 1 ? AiChatMessageRole::User : AiChatMessageRole::Assistant,
                'content' => '履歴'.$index,
                'status' => AiChatMessageStatus::Completed,
            ])->forceFill([
                'id' => str_pad((string) $index, 26, '0', STR_PAD_LEFT),
                'created_at' => $now,
            ])->save();
        }
        $conversation->messages()->create([
            'role' => AiChatMessageRole::Assistant,
            'content' => '送信対象外の失敗案内',
            'status' => AiChatMessageStatus::Error,
            'created_at' => $now->copy()->addSecond(),
        ]);
        $conversation->messages()->create([
            'role' => AiChatMessageRole::Assistant,
            'content' => '',
            'status' => AiChatMessageStatus::Pending,
            'created_at' => $now->copy()->addSecond(),
        ]);
        $expectedMessages = [];
        for ($index = 3; $index <= 12; $index++) {
            $expectedMessages[] = [
                'role' => $index % 2 === 1 ? 'user' : 'assistant',
                'content' => '履歴'.$index,
            ];
        }
        $content = '今回の質問';
        $expectedMessages[] = ['role' => 'user', 'content' => $content];
        $sentMessages = null;
        $geminiService = Mockery::mock(GeminiService::class);
        $geminiService->shouldReceive('generateReply')
            ->once()
            ->andReturnUsing(function (array $messages, string $context) use (&$sentMessages): array {
                $sentMessages = $messages;

                return [
                    'content' => 'テスト用の回答',
                    'model' => 'test-gemini-model',
                    'input_tokens' => 12,
                    'output_tokens' => 5,
                    'response_time_ms' => 25,
                ];
            });
        $service = new SendMessageService;

        // Act
        $message = $service->sendMessage(
            $conversation,
            $content,
            $geminiService,
            new AiChatUsageService,
            $this->titleServiceForUnrelatedTests(),
        )['message'];

        // Assert
        $this->assertSame(AiChatMessageStatus::Completed, $message->status);
        $this->assertCount(11, $sentMessages);
        $this->assertSame($expectedMessages, $sentMessages);
        $this->assertSame(16, $conversation->messages()->count());
    }

    #[Group('external-api')]
    public function test_it_uses_the_section_hierarchy_as_context_when_the_conversation_has_a_section(): void
    {
        // Arrange
        $student = User::factory()->student()->inProgress()->create();
        $certification = Certification::factory()->published()->create(['name' => '基本情報技術者']);
        $part = Part::factory()->forCertification($certification)->published()->create(['title' => '基礎理論']);
        $chapter = Chapter::factory()->forPart($part)->published()->create(['title' => '数値の表現']);
        $section = Section::factory()->forChapter($chapter)->published()->create(['title' => '二進数の変換']);
        Enrollment::factory()->for($student)->learning()->create([
            'certification_id' => $certification->id,
        ]);
        Enrollment::factory()->for($student)->learning()->create([
            'certification_id' => Certification::factory()->published()->create(['name' => 'TOEIC'])->id,
        ]);
        $conversation = AiChatConversation::create([
            'user_id' => $student->id,
            'title' => '教材の相談',
            'section_id' => $section->id,
        ]);
        $sentContext = null;
        $geminiService = Mockery::mock(GeminiService::class);
        $geminiService->shouldReceive('generateReply')
            ->once()
            ->andReturnUsing(function (array $messages, string $context) use (&$sentContext): array {
                $sentContext = $context;

                return [
                    'content' => 'テスト用の回答',
                    'model' => 'test-gemini-model',
                    'input_tokens' => 12,
                    'output_tokens' => 5,
                    'response_time_ms' => 25,
                ];
            });
        $service = new SendMessageService;

        // Act
        $message = $service->sendMessage(
            $conversation,
            '二進数を教えてください。',
            $geminiService,
            new AiChatUsageService,
            $this->titleServiceForUnrelatedTests(),
        )['message'];

        // Assert
        $this->assertSame(AiChatMessageStatus::Completed, $message->status);
        $this->assertSame(
            "対象資格は基本情報技術者です。\n現在の学習箇所は、基礎理論 ＞ 数値の表現 ＞ 二進数の変換です。",
            $sentContext,
        );
    }

    #[Group('external-api')]
    public function test_it_includes_all_of_the_owners_learning_certifications_when_there_is_no_section(): void
    {
        // Arrange
        $student = User::factory()->student()->inProgress()->create();
        Enrollment::factory()->for($student)->learning()->create([
            'certification_id' => Certification::factory()->published()->create(['name' => '基本情報技術者'])->id,
        ]);
        Enrollment::factory()->for($student)->learning()->create([
            'certification_id' => Certification::factory()->published()->create(['name' => '応用情報技術者'])->id,
        ]);
        Enrollment::factory()->for($student)->passed()->create([
            'certification_id' => Certification::factory()->published()->create(['name' => '修了済み資格'])->id,
        ]);
        Enrollment::factory()->for($student)->failed()->create([
            'certification_id' => Certification::factory()->published()->create(['name' => '学習中止の資格'])->id,
        ]);
        Enrollment::factory()->learning()->create([
            'certification_id' => Certification::factory()->published()->create(['name' => '他の受講生の資格'])->id,
        ]);
        $conversation = AiChatConversation::create([
            'user_id' => $student->id,
            'title' => '資格の相談',
        ]);
        $sentContext = null;
        $geminiService = Mockery::mock(GeminiService::class);
        $geminiService->shouldReceive('generateReply')
            ->once()
            ->andReturnUsing(function (array $messages, string $context) use (&$sentContext): array {
                $sentContext = $context;

                return [
                    'content' => 'テスト用の回答',
                    'model' => 'test-gemini-model',
                    'input_tokens' => 12,
                    'output_tokens' => 5,
                    'response_time_ms' => 25,
                ];
            });
        $service = new SendMessageService;

        // Act
        $message = $service->sendMessage(
            $conversation,
            '学習計画を相談したいです。',
            $geminiService,
            new AiChatUsageService,
            $this->titleServiceForUnrelatedTests(),
        )['message'];

        // Assert
        $this->assertSame(AiChatMessageStatus::Completed, $message->status);
        $this->assertContains($sentContext, [
            '受講生の学習中の資格は、基本情報技術者, 応用情報技術者です。',
            '受講生の学習中の資格は、応用情報技術者, 基本情報技術者です。',
        ]);
    }

    #[Group('external-api')]
    public function test_it_sends_empty_context_when_there_is_no_section_or_learning_enrollment(): void
    {
        // Arrange
        $student = User::factory()->student()->inProgress()->create();
        Enrollment::factory()->for($student)->passed()->create();
        Enrollment::factory()->for($student)->failed()->create();
        $conversation = AiChatConversation::create([
            'user_id' => $student->id,
            'title' => '全般相談',
        ]);
        $sentContext = null;
        $geminiService = Mockery::mock(GeminiService::class);
        $geminiService->shouldReceive('generateReply')
            ->once()
            ->andReturnUsing(function (array $messages, string $context) use (&$sentContext): array {
                $sentContext = $context;

                return [
                    'content' => 'テスト用の回答',
                    'model' => 'test-gemini-model',
                    'input_tokens' => 12,
                    'output_tokens' => 5,
                    'response_time_ms' => 25,
                ];
            });
        $service = new SendMessageService;

        // Act
        $message = $service->sendMessage(
            $conversation,
            '学習習慣を相談したいです。',
            $geminiService,
            new AiChatUsageService,
            $this->titleServiceForUnrelatedTests(),
        )['message'];

        // Assert
        $this->assertSame(AiChatMessageStatus::Completed, $message->status);
        $this->assertSame('', $sentContext);
    }

    #[Group('external-api')]
    public function test_the_daily_limit_applies_across_conversations_and_blocks_the_fifty_first_send(): void
    {
        $sentAt = Carbon::parse('2026-11-07 10:00:00', 'Asia/Tokyo');
        $this->travelTo($sentAt);
        $student = User::factory()->student()->inProgress()->create();
        $firstConversation = AiChatConversation::create([
            'user_id' => $student->id,
            'title' => '最初の相談',
        ]);
        $secondConversation = AiChatConversation::create([
            'user_id' => $student->id,
            'title' => '別の相談',
        ]);
        $usage = AiChatDailyUsage::create([
            'user_id' => $student->id,
            'usage_date' => '2026-11-07',
            'success_count' => 49,
        ]);
        $geminiService = Mockery::mock(GeminiService::class);
        $geminiService->shouldReceive('generateReply')->once()->andReturn([
            'content' => 'AIの回答',
            'model' => 'test-gemini-model',
            'input_tokens' => 12,
            'output_tokens' => 5,
            'response_time_ms' => 25,
        ]);
        $service = new SendMessageService;
        $usageService = new AiChatUsageService;

        $message = $service->sendMessage(
            $firstConversation,
            '50回目の質問',
            $geminiService,
            $usageService,
            $this->titleServiceForUnrelatedTests(),
        )['message'];

        $this->assertSame(AiChatMessageStatus::Completed, $message->status);
        $this->assertSame(50, $usage->refresh()->success_count);
        $this->assertSame(0, $usage->reserved_count);

        try {
            $service->sendMessage(
                $secondConversation,
                '51回目の質問',
                $geminiService,
                $usageService,
                $this->titleServiceForUnrelatedTests(),
            );
            $this->fail('51回目の送信は拒否される必要があります。');
        } catch (HttpResponseException $exception) {
            $response = $exception->getResponse();
            $this->assertSame(429, $response->getStatusCode());
            $this->assertSame(
                '本日の利用上限に達しました。明日 0:00 以降に再度ご利用ください。',
                $response->getData(true)['message'],
            );
        }

        $this->assertSame(0, $secondConversation->messages()->count());
        $this->assertSame(50, $usage->refresh()->success_count);
        $this->assertSame(0, $usage->reserved_count);
    }

    #[Group('external-api')]
    public function test_a_failed_send_counts_toward_the_daily_limit_without_releasing_another_reserved_slot(): void
    {
        $this->travelTo(Carbon::parse('2026-11-07 10:00:00', 'Asia/Tokyo'));
        $student = User::factory()->student()->inProgress()->create();
        $conversation = AiChatConversation::create([
            'user_id' => $student->id,
            'title' => 'テスト用の相談',
        ]);
        $usage = AiChatDailyUsage::create([
            'user_id' => $student->id,
            'usage_date' => '2026-11-07',
            'success_count' => 48,
            'reserved_count' => 1,
        ]);
        $geminiService = Mockery::mock(GeminiService::class);
        $geminiService->shouldReceive('generateReply')
            ->once()
            ->andThrow(new RuntimeException('テスト用のAPIエラー'));

        $message = (new SendMessageService)->sendMessage(
            $conversation,
            '失敗時の質問',
            $geminiService,
            new AiChatUsageService,
            $this->titleServiceForUnrelatedTests(),
        )['message'];

        $this->assertSame(AiChatMessageStatus::Error, $message->status);
        $this->assertSame(48, $usage->refresh()->success_count);
        $this->assertSame(1, $usage->failed_count);
        $this->assertSame(1, $usage->reserved_count);

        try {
            (new SendMessageService)->sendMessage(
                $conversation,
                '上限到達後の質問',
                $geminiService,
                new AiChatUsageService,
                $this->titleServiceForUnrelatedTests(),
            );
            $this->fail('利用上限に達したため送信は拒否される必要があります。');
        } catch (HttpResponseException $exception) {
            $this->assertSame(429, $exception->getResponse()->getStatusCode());
        }

        $this->assertSame(2, $conversation->messages()->count());
        $this->assertSame(48, $usage->refresh()->success_count);
        $this->assertSame(1, $usage->failed_count);
        $this->assertSame(1, $usage->reserved_count);
    }

    #[Group('external-api')]
    public function test_a_reply_saved_after_japan_midnight_counts_on_the_day_the_question_was_sent(): void
    {
        $this->travelTo(Carbon::parse('2026-11-07 23:59:59', 'Asia/Tokyo'));
        $midnight = Carbon::parse('2026-11-08 00:00:00', 'Asia/Tokyo');
        $student = User::factory()->student()->inProgress()->create();
        $conversation = AiChatConversation::create([
            'user_id' => $student->id,
            'title' => '日付切り替えの相談',
        ]);
        $usage = AiChatDailyUsage::create([
            'user_id' => $student->id,
            'usage_date' => '2026-11-07',
            'success_count' => 49,
        ]);
        $geminiService = Mockery::mock(GeminiService::class);
        $geminiService->shouldReceive('generateReply')->twice()->andReturnUsing(function () use ($midnight): array {
            $this->travelTo($midnight);

            return [
                'content' => 'AIの回答',
                'model' => 'test-gemini-model',
                'input_tokens' => 12,
                'output_tokens' => 5,
                'response_time_ms' => 25,
            ];
        });
        $service = new SendMessageService;
        $usageService = new AiChatUsageService;

        $firstMessage = $service->sendMessage(
            $conversation,
            '日付が変わる前の質問',
            $geminiService,
            $usageService,
            $this->titleServiceForUnrelatedTests(),
        )['message'];

        $this->assertSame('2026-11-08', $firstMessage->created_at->toDateString());
        $this->assertSame(AiChatMessageStatus::Completed, $firstMessage->status);
        $this->assertSame(50, $usage->refresh()->success_count);
        $this->assertSame(0, $usage->reserved_count);
        $this->assertDatabaseCount('ai_chat_daily_usages', 1);

        $secondMessage = $service->sendMessage(
            $conversation,
            '日付が変わった後の質問',
            $geminiService,
            $usageService,
            $this->titleServiceForUnrelatedTests(),
        )['message'];

        $this->assertSame(AiChatMessageStatus::Completed, $secondMessage->status);
        $this->assertDatabaseHas('ai_chat_daily_usages', [
            'user_id' => $student->id,
            'usage_date' => '2026-11-08',
            'success_count' => 1,
            'reserved_count' => 0,
        ]);
        $this->assertSame(50, $usage->refresh()->success_count);
    }

    private function titleServiceForUnrelatedTests(): AiChatTitleService
    {
        $geminiService = Mockery::mock(GeminiService::class);
        $geminiService->shouldReceive('generateReply')->andReturn(['content' => 'テスト用のタイトル']);

        return new AiChatTitleService($geminiService);
    }
}
