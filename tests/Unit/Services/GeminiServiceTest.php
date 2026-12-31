<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Services\GeminiService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

#[Group('external-api')]
class GeminiServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }

    public function test_generate_reply_combines_text_parts_and_returns_response_metadata(): void
    {
        // Arrange
        $messages = [
            [
                'role' => 'user',
                'content' => 'テスト用の質問',
            ],
        ];
        $context = 'テスト用の資格';

        $responseBody = [
            'usageMetadata' => [
                'promptTokenCount' => 12,
                'candidatesTokenCount' => 5,
            ],
            'candidates' => [
                [
                    'content' => [
                        'parts' => [
                            ['text' => 'テスト用の'],
                            ['text' => '回答'],
                        ],
                    ],
                ],
            ],
        ];

        config([
            'services.gemini.model' => 'test-gemini-model',
            'services.gemini.gemini_api_key' => 'test-api-key',
        ]);

        Http::fake([
            'https://generativelanguage.googleapis.com/v1beta/models/test-gemini-model:generateContent' => Http::response($responseBody, 200),
        ]);

        $service = new GeminiService;

        // Act
        $result = $service->generateReply($messages, $context);

        // Assert
        $this->assertSame('テスト用の回答', $result['content']);
        $this->assertSame('test-gemini-model', $result['model']);
        $this->assertSame(12, $result['input_tokens']);
        $this->assertSame(5, $result['output_tokens']);
        $this->assertGreaterThanOrEqual(0, $result['response_time_ms']);
    }

    public function test_generate_reply_preserves_http_status_and_body_in_request_exception(): void
    {
        // Arrage
        $messages = [
            [
                'role' => 'user',
                'content' => 'テスト用の質問',
            ],
        ];
        $context = 'テスト用の資格';

        config([
            'services.gemini.model' => 'test-gemini-model',
            'services.gemini.gemini_api_key' => 'test-api-key',
        ]);

        Http::fake([
            'https://generativelanguage.googleapis.com/v1beta/models/test-gemini-model:generateContent' => Http::response([
                'error' => ['message' => 'テスト用のサーバーエラー'],
            ], 500),
        ]);

        $service = new GeminiService;

        // Act
        try {
            $service->generateReply($messages, $context);
        } catch (RequestException $e) {
            $this->assertSame(500, $e->response->status());
            $this->assertSame(
                'テスト用のサーバーエラー',
                $e->response->json('error.message'),
            );

            return;
        }

        // Assert
        $this->fail('RequestException が投げられるはずです。');
    }

    public function test_generate_reply_throws_when_a_successful_response_has_empty_reply_text(): void
    {
        // Arrange
        $messages = [
            [
                'role' => 'user',
                'content' => 'テスト用の質問',
            ],
        ];
        $context = 'テスト用の資格';

        $responseBody = [
            'usageMetadata' => [
                'promptTokenCount' => 12,
                'candidatesTokenCount' => 5,
            ],
            'candidates' => [
                [
                    'content' => [
                        'parts' => [
                            ['text' => ''],
                            ['text' => ''],
                        ],
                    ],
                ],
            ],
        ];

        config([
            'services.gemini.model' => 'test-gemini-model',
            'services.gemini.gemini_api_key' => 'test-api-key',
        ]);

        Http::fake([
            'https://generativelanguage.googleapis.com/v1beta/models/test-gemini-model:generateContent' => Http::response($responseBody, 200),
        ]);

        $service = new GeminiService;

        // Assert
        $this->expectException(\RuntimeException::class);

        // Act
        $service->generateReply($messages, $context);
    }

    public function test_it_throws_without_sending_a_request_when_the_model_is_missing(): void
    {
        // Arrange
        config([
            'services.gemini.model' => '',
            'services.gemini.gemini_api_key' => 'test-api-key',
        ]);

        Http::fake();
        $service = new GeminiService;

        // Assert
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('GeminiのModel名が設定されていません');

        // Act
        try {
            $service->generateReply([], '');
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_it_throws_without_sending_a_request_when_the_api_key_is_missing(): void
    {
        // Arrange
        config([
            'services.gemini.model' => 'test-gemini-model',
            'services.gemini.gemini_api_key' => '',
        ]);

        Http::fake();
        $service = new GeminiService;

        // Assert
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Gemini APIキーが設定されていません。');

        // Act
        try {
            $service->generateReply([], '');
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_it_throws_when_a_reply_part_has_an_invalid_format(): void
    {
        // Arrange
        config([
            'services.gemini.model' => 'test-gemini-model',
            'services.gemini.gemini_api_key' => 'test-api-key',
        ]);

        $responseBody = [
            'candidates' => [
                [
                    'content' => [
                        'parts' => ['invalid-part'],
                    ],
                ],
            ],
        ];

        Http::fake([
            'https://generativelanguage.googleapis.com/v1beta/models/test-gemini-model:generateContent' => Http::response($responseBody, 200),
        ]);
        $service = new GeminiService;

        // Assert
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Geminiの回答形式が不正です。');

        // Act
        $service->generateReply([], '');
    }

    public function test_it_throws_when_there_are_no_reply_candidates(): void
    {
        // Arrange
        config([
            'services.gemini.model' => 'test-gemini-model',
            'services.gemini.gemini_api_key' => 'test-api-key',
        ]);

        $responseBody = ['candidates' => []];

        Http::fake([
            'https://generativelanguage.googleapis.com/v1beta/models/test-gemini-model:generateContent' => Http::response($responseBody, 200),
        ]);
        $service = new GeminiService;

        // Assert
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Geminiの回答が存在しません。');

        // Act
        $service->generateReply([], '');
    }

    public function test_it_throws_when_the_response_is_not_valid_json(): void
    {
        // Arrange
        config([
            'services.gemini.model' => 'test-gemini-model',
            'services.gemini.gemini_api_key' => 'test-api-key',
        ]);

        $responseBody = 'invalid JSON';

        Http::fake([
            'https://generativelanguage.googleapis.com/v1beta/models/test-gemini-model:generateContent' => Http::response($responseBody, 200),
        ]);
        $service = new GeminiService;

        // Assert
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Geminiの応答形式が不正です。');

        // Act
        $service->generateReply([], '');
    }

    public function test_generate_reply_throws_when_the_connection_fails(): void
    {
        // Arrange
        $messages = [
            [
                'role' => 'user',
                'content' => 'テスト用の質問',
            ],
        ];
        $context = 'テスト用の資格';

        config([
            'services.gemini.model' => 'test-gemini-model',
            'services.gemini.gemini_api_key' => 'test-api-key',
        ]);

        Http::fake(
            fn () => throw new ConnectionException('接続に失敗しました'),
        );

        $service = new GeminiService;

        // Assert
        $this->expectException(ConnectionException::class);

        // Act
        $service->generateReply($messages, $context);
    }

    public function test_generate_reply_sends_the_expected_prompt_structure(): void
    {
        // Arrange
        $messages = [
            ['role' => 'user', 'content' => 'テスト用の質問1'],
            ['role' => 'assistant', 'content' => 'テスト用の回答'],
            ['role' => 'user', 'content' => 'テスト用の質問2'],
        ];
        $context = 'テスト用の資格';

        $responseBody = [
            'usageMetadata' => [
                'promptTokenCount' => 12,
                'candidatesTokenCount' => 5,
            ],
            'candidates' => [
                [
                    'content' => [
                        'parts' => [
                            ['text' => 'テスト用の'],
                            ['text' => '回答'],
                        ],
                    ],
                ],
            ],
        ];

        config([
            'services.gemini.model' => 'test-gemini-model',
            'services.gemini.gemini_api_key' => 'test-api-key',
        ]);

        Http::fake([
            'https://generativelanguage.googleapis.com/v1beta/models/test-gemini-model:generateContent' => Http::response($responseBody, 200),
        ]);

        $service = new GeminiService;

        // Act
        $service->generateReply($messages, $context);

        // Assert
        Http::assertSentCount(1);
        Http::assertSent(function (Request $request): bool {
            return $request['contents'][0]['role'] === 'user'
                && $request['contents'][0]['parts'][0]['text'] === 'テスト用の質問1'
                && $request['systemInstruction']['parts'][0]['text'] === 'テスト用の資格';
        });
        Http::assertSent(function (Request $request): bool {
            return $request['contents'][1]['role'] === 'model'
                && $request['contents'][1]['parts'][0]['text'] === 'テスト用の回答'
                && $request['systemInstruction']['parts'][0]['text'] === 'テスト用の資格';
        });
        Http::assertSent(function (Request $request): bool {
            return $request['contents'][2]['role'] === 'user'
                && $request['contents'][2]['parts'][0]['text'] === 'テスト用の質問2'
                && $request['systemInstruction']['parts'][0]['text'] === 'テスト用の資格';
        });
    }

    public function test_generate_reply_succeeds_when_called_again_after_a_temporary_error(): void
    {
        // Arrange
        $messages = [
            ['role' => 'user', 'content' => 'テスト用の質問1'],
            ['role' => 'assistant', 'content' => 'テスト用の回答'],
            ['role' => 'user', 'content' => 'テスト用の質問2'],
        ];
        $context = 'テスト用の資格';

        $responseBody = [
            'usageMetadata' => [
                'promptTokenCount' => 12,
                'candidatesTokenCount' => 5,
            ],
            'candidates' => [
                [
                    'content' => [
                        'parts' => [
                            ['text' => 'テスト用の'],
                            ['text' => '回答'],
                        ],
                    ],
                ],
            ],
        ];

        config([
            'services.gemini.model' => 'test-gemini-model',
            'services.gemini.gemini_api_key' => 'test-api-key',
        ]);

        Http::fake([
            'https://generativelanguage.googleapis.com/v1beta/models/test-gemini-model:generateContent' => Http::sequence()
                ->push(['error' => ['message' => '一時的なError']], 503)
                ->push($responseBody, 200),
        ]);

        $service = new GeminiService;

        // Act
        try {
            $service->generateReply($messages, $context);
            $this->fail('1回目はRequestExceptionが発生するはずです。');
        } catch (RequestException $e) {
            $this->assertSame(503, $e->response->status());
        }

        $result = $service->generateReply($messages, $context);

        // Assert
        Http::assertSentCount(2);
        $this->assertSame('テスト用の回答', $result['content']);
        $this->assertSame('test-gemini-model', $result['model']);
        $this->assertSame(12, $result['input_tokens']);
        $this->assertSame(5, $result['output_tokens']);
        $this->assertGreaterThanOrEqual(0, $result['response_time_ms']);
    }

    public function test_unconfigured_http_request_is_blocked(): void
    {
        // Assert
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('without a matching fake');

        // Act
        Http::get('https://api.example.test/unconfigured');
    }
}
