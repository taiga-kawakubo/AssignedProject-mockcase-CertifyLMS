<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Models\GoogleCredential;
use App\Models\User;
use App\Services\GoogleOAuthService;
use Google\Client;
use Google\Service\Calendar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

#[Group('external-api')]
class GoogleOAuthServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_authorization_url_contains_the_configured_parameters_and_state(): void
    {
        // Arrange
        config([
            'services.google.client_id' => 'test-google-client-id',
            'services.google.client_secret' => 'test-google-client-secret',
            'services.google.redirect_uri' => 'http://localhost:8000/settings/google-calendar/callback',
        ]);

        $state = 'test-oauth-state';

        $service = app(GoogleOAuthService::class);

        // Act
        $url = $service->authorizationUrl($state);

        $query = parse_url($url, PHP_URL_QUERY);

        // Assert
        $this->assertIsString($query);
        parse_str($query, $parameters);

        $this->assertSame($state, $parameters['state']);
        $this->assertSame('consent', $parameters['prompt']);
        $this->assertSame('test-google-client-id', $parameters['client_id']);
        $this->assertSame(
            'http://localhost:8000/settings/google-calendar/callback',
            $parameters['redirect_uri'],
        );
        $this->assertSame('offline', $parameters['access_type']);
        $this->assertSame('code', $parameters['response_type']);
        $this->assertEqualsCanonicalizing(
            ['openid', Calendar::CALENDAR_FREEBUSY, Calendar::CALENDAR_EVENTS],
            explode(' ', $parameters['scope']),
        );
    }

    public function test_exchange_code_returns_tokens_with_the_verified_google_subject(): void
    {
        // Arrange
        $code = 'test-authorization-code';

        $tokens = [
            'access_token' => 'test-access-token',
            'refresh_token' => 'test-refresh-token',
            'expires_in' => 3600,
            'scope' => Calendar::CALENDAR_FREEBUSY.' '.Calendar::CALENDAR_EVENTS,
            'id_token' => 'test-id-token',
        ];

        $client = Mockery::mock(Client::class)->makePartial();
        foreach ([
            'execute',
            'fetchAccessTokenWithRefreshToken',
            'fetchAccessTokenWithAuthCode',
            'verifyIdToken',
        ] as $method) {
            $client->shouldReceive($method)
                ->byDefault()
                ->andThrow(new \RuntimeException(
                    "Google Clientの{$method}にモックが設定されていません。",
                ));
        }

        $client->shouldReceive('fetchAccessTokenWithAuthCode')
            ->once()
            ->with($code)
            ->andReturn($tokens);

        $client->shouldReceive('verifyIdToken')
            ->once()
            ->with('test-id-token')
            ->andReturn(['sub' => 'google-account-123']);

        $service = new GoogleOAuthService($client);

        // Act
        $result = $service->exchangeCode($code);

        $expected = $tokens;
        $expected['google_sub'] = 'google-account-123';

        // Assert
        $this->assertSame($expected, $result);
    }

    public function test_exchange_code_throws_when_the_token_response_contains_an_error(): void
    {
        // Arrange
        $code = 'test-authorization-code';

        $tokens = [
            'access_token' => 'test-access-token',
            'refresh_token' => 'test-refresh-token',
            'expires_in' => 3600,
            'scope' => Calendar::CALENDAR_FREEBUSY.' '.Calendar::CALENDAR_EVENTS,
            'id_token' => 'test-id-token',
            'error' => 'invalid_grant',
        ];

        $client = Mockery::mock(Client::class)->makePartial();
        foreach ([
            'execute',
            'fetchAccessTokenWithRefreshToken',
            'fetchAccessTokenWithAuthCode',
            'verifyIdToken',
        ] as $method) {
            $client->shouldReceive($method)
                ->byDefault()
                ->andThrow(new \RuntimeException(
                    "Google Clientの{$method}にモックが設定されていません。",
                ));
        }

        $client->shouldReceive('fetchAccessTokenWithAuthCode')
            ->once()
            ->with($code)
            ->andReturn($tokens);

        $service = new GoogleOAuthService($client);

        // Assert
        $this->expectException(\RuntimeException::class);

        // Act
        $service->exchangeCode($code);
    }

    public function test_exchange_code_throws_when_the_access_token_is_missing(): void
    {
        // Arrange
        $code = 'test-authorization-code';

        $tokens = [
            'access_token' => 'test-access-token',
            'refresh_token' => 'test-refresh-token',
            'expires_in' => 3600,
            'scope' => Calendar::CALENDAR_FREEBUSY.' '.Calendar::CALENDAR_EVENTS,
            'id_token' => 'test-id-token',
        ];

        unset($tokens['access_token']);

        $client = Mockery::mock(Client::class)->makePartial();
        foreach ([
            'execute',
            'fetchAccessTokenWithRefreshToken',
            'fetchAccessTokenWithAuthCode',
            'verifyIdToken',
        ] as $method) {
            $client->shouldReceive($method)
                ->byDefault()
                ->andThrow(new \RuntimeException(
                    "Google Clientの{$method}にモックが設定されていません。",
                ));
        }

        $client->shouldReceive('fetchAccessTokenWithAuthCode')
            ->once()
            ->with($code)
            ->andReturn($tokens);

        $service = new GoogleOAuthService($client);

        // Assert
        $this->expectException(\RuntimeException::class);

        // Act
        $service->exchangeCode($code);
    }

    public function test_exchange_code_throws_when_the_access_token_is_empty(): void
    {
        // Arrange
        $code = 'test-authorization-code';

        $tokens = [
            'access_token' => '',
            'refresh_token' => 'test-refresh-token',
            'expires_in' => 3600,
            'scope' => Calendar::CALENDAR_FREEBUSY.' '.Calendar::CALENDAR_EVENTS,
            'id_token' => 'test-id-token',
        ];

        $client = Mockery::mock(Client::class)->makePartial();
        foreach ([
            'execute',
            'fetchAccessTokenWithRefreshToken',
            'fetchAccessTokenWithAuthCode',
            'verifyIdToken',
        ] as $method) {
            $client->shouldReceive($method)
                ->byDefault()
                ->andThrow(new \RuntimeException(
                    "Google Clientの{$method}にモックが設定されていません。",
                ));
        }

        $client->shouldReceive('fetchAccessTokenWithAuthCode')
            ->once()
            ->with($code)
            ->andReturn($tokens);

        $service = new GoogleOAuthService($client);

        // Assert
        $this->expectException(\RuntimeException::class);

        // Act
        $service->exchangeCode($code);
    }

    public function test_exchange_code_throws_when_the_scope_is_missing(): void
    {
        // Arrange
        $code = 'test-authorization-code';

        $tokens = [
            'access_token' => 'test-access-token',
            'refresh_token' => 'test-refresh-token',
            'expires_in' => 3600,
            'scope' => Calendar::CALENDAR_FREEBUSY.' '.Calendar::CALENDAR_EVENTS,
            'id_token' => 'test-id-token',
        ];

        unset($tokens['scope']);

        $client = Mockery::mock(Client::class)->makePartial();
        foreach ([
            'execute',
            'fetchAccessTokenWithRefreshToken',
            'fetchAccessTokenWithAuthCode',
            'verifyIdToken',
        ] as $method) {
            $client->shouldReceive($method)
                ->byDefault()
                ->andThrow(new \RuntimeException(
                    "Google Clientの{$method}にモックが設定されていません。",
                ));
        }

        $client->shouldReceive('fetchAccessTokenWithAuthCode')
            ->once()
            ->with($code)
            ->andReturn($tokens);

        $service = new GoogleOAuthService($client);

        // Assert
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Googleの権限を確認できませんでした。');

        // Act
        $service->exchangeCode($code);
    }

    public function test_exchange_code_throws_when_the_scope_is_invalid(): void
    {
        // Arrange
        $code = 'test-authorization-code';

        $tokens = [
            'access_token' => 'test-access-token',
            'refresh_token' => 'test-refresh-token',
            'expires_in' => 3600,
            'scope' => [Calendar::CALENDAR_FREEBUSY.' '.Calendar::CALENDAR_EVENTS],
            'id_token' => 'test-id-token',
        ];

        $client = Mockery::mock(Client::class)->makePartial();
        foreach ([
            'execute',
            'fetchAccessTokenWithRefreshToken',
            'fetchAccessTokenWithAuthCode',
            'verifyIdToken',
        ] as $method) {
            $client->shouldReceive($method)
                ->byDefault()
                ->andThrow(new \RuntimeException(
                    "Google Clientの{$method}にモックが設定されていません。",
                ));
        }

        $client->shouldReceive('fetchAccessTokenWithAuthCode')
            ->once()
            ->with($code)
            ->andReturn($tokens);

        $service = new GoogleOAuthService($client);

        // Assert
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Googleの権限を確認できませんでした。');

        // Act
        $service->exchangeCode($code);
    }

    public function test_exchange_code_throws_when_a_required_calendar_scope_is_missing(): void
    {
        // Arrange
        $code = 'test-authorization-code';

        $tokens = [
            'access_token' => 'test-access-token',
            'refresh_token' => 'test-refresh-token',
            'expires_in' => 3600,
            'scope' => Calendar::CALENDAR_FREEBUSY,
            'id_token' => 'test-id-token',
        ];

        $client = Mockery::mock(Client::class)->makePartial();
        foreach ([
            'execute',
            'fetchAccessTokenWithRefreshToken',
            'fetchAccessTokenWithAuthCode',
            'verifyIdToken',
        ] as $method) {
            $client->shouldReceive($method)
                ->byDefault()
                ->andThrow(new \RuntimeException(
                    "Google Clientの{$method}にモックが設定されていません。",
                ));
        }

        $client->shouldReceive('fetchAccessTokenWithAuthCode')
            ->once()
            ->with($code)
            ->andReturn($tokens);

        $service = new GoogleOAuthService($client);

        // Assert
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('必要なGoogleカレンダーの権限がありません。');

        // Act
        $service->exchangeCode($code);
    }

    public function test_exchange_code_throws_when_the_token_expiration_is_invalid(): void
    {
        // Arrange
        $code = 'test-authorization-code';

        $tokens = [
            'access_token' => 'test-access-token',
            'refresh_token' => 'test-refresh-token',
            'expires_in' => [3600],
            'scope' => Calendar::CALENDAR_FREEBUSY.' '.Calendar::CALENDAR_EVENTS,
            'id_token' => 'test-id-token',
        ];

        $client = Mockery::mock(Client::class)->makePartial();
        foreach ([
            'execute',
            'fetchAccessTokenWithRefreshToken',
            'fetchAccessTokenWithAuthCode',
            'verifyIdToken',
        ] as $method) {
            $client->shouldReceive($method)
                ->byDefault()
                ->andThrow(new \RuntimeException(
                    "Google Clientの{$method}にモックが設定されていません。",
                ));
        }

        $client->shouldReceive('fetchAccessTokenWithAuthCode')
            ->once()
            ->with($code)
            ->andReturn($tokens);

        $service = new GoogleOAuthService($client);

        // Assert
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Googleのトークン有効期限が不正です。');

        // Act
        $service->exchangeCode($code);
    }

    public function test_exchange_code_throws_when_the_id_token_is_missing(): void
    {
        // Arrange
        $code = 'test-authorization-code';

        $tokens = [
            'access_token' => 'test-access-token',
            'refresh_token' => 'test-refresh-token',
            'expires_in' => 3600,
            'scope' => Calendar::CALENDAR_FREEBUSY.' '.Calendar::CALENDAR_EVENTS,
            'id_token' => 'test-id-token',
        ];

        unset($tokens['id_token']);

        $client = Mockery::mock(Client::class)->makePartial();
        foreach ([
            'execute',
            'fetchAccessTokenWithRefreshToken',
            'fetchAccessTokenWithAuthCode',
            'verifyIdToken',
        ] as $method) {
            $client->shouldReceive($method)
                ->byDefault()
                ->andThrow(new \RuntimeException(
                    "Google Clientの{$method}にモックが設定されていません。",
                ));
        }

        $client->shouldReceive('fetchAccessTokenWithAuthCode')
            ->once()
            ->with($code)
            ->andReturn($tokens);

        $service = new GoogleOAuthService($client);

        // Assert
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('GoogleのIDトークンを取得できませんでした。');

        // Act
        $service->exchangeCode($code);
    }

    public function test_exchange_code_throws_when_the_id_token_is_empty(): void
    {
        // Arrange
        $code = 'test-authorization-code';

        $tokens = [
            'access_token' => 'test-access-token',
            'refresh_token' => 'test-refresh-token',
            'expires_in' => 3600,
            'scope' => Calendar::CALENDAR_FREEBUSY.' '.Calendar::CALENDAR_EVENTS,
            'id_token' => '',
        ];

        $client = Mockery::mock(Client::class)->makePartial();
        foreach ([
            'execute',
            'fetchAccessTokenWithRefreshToken',
            'fetchAccessTokenWithAuthCode',
            'verifyIdToken',
        ] as $method) {
            $client->shouldReceive($method)
                ->byDefault()
                ->andThrow(new \RuntimeException(
                    "Google Clientの{$method}にモックが設定されていません。",
                ));
        }

        $client->shouldReceive('fetchAccessTokenWithAuthCode')
            ->once()
            ->with($code)
            ->andReturn($tokens);

        $service = new GoogleOAuthService($client);

        // Assert
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('GoogleのIDトークンを取得できませんでした。');

        // Act
        $service->exchangeCode($code);
    }

    public function test_exchange_code_throws_when_id_token_verification_fails(): void
    {
        // Arrange
        $code = 'test-authorization-code';

        $tokens = [
            'access_token' => 'test-access-token',
            'refresh_token' => 'test-refresh-token',
            'expires_in' => 3600,
            'scope' => Calendar::CALENDAR_FREEBUSY.' '.Calendar::CALENDAR_EVENTS,
            'id_token' => 'test-id-token',
        ];

        $client = Mockery::mock(Client::class)->makePartial();
        foreach ([
            'execute',
            'fetchAccessTokenWithRefreshToken',
            'fetchAccessTokenWithAuthCode',
            'verifyIdToken',
        ] as $method) {
            $client->shouldReceive($method)
                ->byDefault()
                ->andThrow(new \RuntimeException(
                    "Google Clientの{$method}にモックが設定されていません。",
                ));
        }

        $client->shouldReceive('fetchAccessTokenWithAuthCode')
            ->once()
            ->with($code)
            ->andReturn($tokens);

        $client->shouldReceive('verifyIdToken')
            ->once()
            ->with('test-id-token')
            ->andReturn(false);

        $service = new GoogleOAuthService($client);

        // Assert
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('GoogleのIDトークンが無効です。');

        // Act
        $service->exchangeCode($code);
    }

    public function test_exchange_code_throws_when_the_google_subject_is_missing(): void
    {
        // Arrange
        $code = 'test-authorization-code';

        $tokens = [
            'access_token' => 'test-access-token',
            'refresh_token' => 'test-refresh-token',
            'expires_in' => 3600,
            'scope' => Calendar::CALENDAR_FREEBUSY.' '.Calendar::CALENDAR_EVENTS,
            'id_token' => 'test-id-token',
        ];

        $client = Mockery::mock(Client::class)->makePartial();
        foreach ([
            'execute',
            'fetchAccessTokenWithRefreshToken',
            'fetchAccessTokenWithAuthCode',
            'verifyIdToken',
        ] as $method) {
            $client->shouldReceive($method)
                ->byDefault()
                ->andThrow(new \RuntimeException(
                    "Google Clientの{$method}にモックが設定されていません。",
                ));
        }

        $client->shouldReceive('fetchAccessTokenWithAuthCode')
            ->once()
            ->with($code)
            ->andReturn($tokens);

        $client->shouldReceive('verifyIdToken')
            ->once()
            ->with('test-id-token')
            ->andReturn([]);

        $service = new GoogleOAuthService($client);

        // Assert
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Googleアカウントを識別できませんでした。');

        // Act
        $service->exchangeCode($code);
    }

    public function test_exchange_code_throws_when_the_google_subject_is_invalid(): void
    {
        // Arrange
        $code = 'test-authorization-code';

        $tokens = [
            'access_token' => 'test-access-token',
            'refresh_token' => 'test-refresh-token',
            'expires_in' => 3600,
            'scope' => Calendar::CALENDAR_FREEBUSY.' '.Calendar::CALENDAR_EVENTS,
            'id_token' => 'test-id-token',
        ];

        $client = Mockery::mock(Client::class)->makePartial();
        foreach ([
            'execute',
            'fetchAccessTokenWithRefreshToken',
            'fetchAccessTokenWithAuthCode',
            'verifyIdToken',
        ] as $method) {
            $client->shouldReceive($method)
                ->byDefault()
                ->andThrow(new \RuntimeException(
                    "Google Clientの{$method}にモックが設定されていません。",
                ));
        }

        $client->shouldReceive('fetchAccessTokenWithAuthCode')
            ->once()
            ->with($code)
            ->andReturn($tokens);

        $client->shouldReceive('verifyIdToken')
            ->once()
            ->with('test-id-token')
            ->andReturn(['sub' => ['google-account-123']]);

        $service = new GoogleOAuthService($client);

        // Assert
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Googleアカウントを識別できませんでした。');

        // Act
        $service->exchangeCode($code);
    }

    public function test_authenticated_client_uses_the_stored_access_token_without_refreshing_when_valid(): void
    {
        // Arrange
        $credential = new GoogleCredential([
            'access_token' => 'stored-access-token',
            'expires_at' => now()->addHour(),
        ]);

        $client = Mockery::mock(Client::class)->makePartial();
        foreach ([
            'execute',
            'fetchAccessTokenWithRefreshToken',
            'fetchAccessTokenWithAuthCode',
            'verifyIdToken',
        ] as $method) {
            $client->shouldReceive($method)
                ->byDefault()
                ->andThrow(new \RuntimeException(
                    "Google Clientの{$method}にモックが設定されていません。",
                ));
        }

        $client->shouldNotReceive('fetchAccessTokenWithRefreshToken');

        $service = new GoogleOAuthService($client);

        // Act
        $result = $service->authenticatedClient($credential);

        // Assert
        $this->assertSame($client, $result);

        $this->assertSame(
            ['access_token' => 'stored-access-token'],
            $result->getAccessToken(),
        );
    }

    public function test_authenticated_client_refreshes_the_access_token_when_expired(): void
    {
        // Arrange
        $now = now()->startOfSecond();
        $this->travelTo($now);

        $user = User::factory()->coach()->create();

        $credential = $user->googleCredential()->create([
            'access_token' => 'stored-access-token',
            'refresh_token' => 'stored-refresh-token',
            'google_sub' => 'google-account-123',
            'expires_at' => $now->copy()->subHour(),
            'calendar_id' => 'primary',
            'connected_at' => $now,
        ]);

        $tokens = [
            'access_token' => 'refreshed-access-token',
            'expires_in' => 3600,
        ];

        $client = Mockery::mock(Client::class)->makePartial();
        foreach ([
            'execute',
            'fetchAccessTokenWithRefreshToken',
            'fetchAccessTokenWithAuthCode',
            'verifyIdToken',
        ] as $method) {
            $client->shouldReceive($method)
                ->byDefault()
                ->andThrow(new \RuntimeException(
                    "Google Clientの{$method}にモックが設定されていません。",
                ));
        }

        $client->shouldReceive('fetchAccessTokenWithRefreshToken')
            ->once()
            ->with('stored-refresh-token')
            ->andReturn($tokens);

        $service = new GoogleOAuthService($client);

        // Act
        $result = $service->authenticatedClient($credential);

        // Assert
        $this->assertSame(
            ['access_token' => 'refreshed-access-token'],
            $result->getAccessToken(),
        );
    }

    public function test_authenticated_client_refreshes_the_access_token_when_expiring_within_one_minute(): void
    {
        // Arrange
        $now = now()->startOfSecond();
        $this->travelTo($now);

        $user = User::factory()->coach()->create();

        $credential = $user->googleCredential()->create([
            'access_token' => 'stored-access-token',
            'refresh_token' => 'stored-refresh-token',
            'google_sub' => 'google-account-123',
            'expires_at' => $now->copy()->addminute(),
            'calendar_id' => 'primary',
            'connected_at' => $now,
        ]);

        $tokens = [
            'access_token' => 'refreshed-access-token',
            'expires_in' => 3600,
        ];

        $client = Mockery::mock(Client::class)->makePartial();
        foreach ([
            'execute',
            'fetchAccessTokenWithRefreshToken',
            'fetchAccessTokenWithAuthCode',
            'verifyIdToken',
        ] as $method) {
            $client->shouldReceive($method)
                ->byDefault()
                ->andThrow(new \RuntimeException(
                    "Google Clientの{$method}にモックが設定されていません。",
                ));
        }

        $client->shouldReceive('fetchAccessTokenWithRefreshToken')
            ->once()
            ->with('stored-refresh-token')
            ->andReturn($tokens);

        $service = new GoogleOAuthService($client);

        // Act
        $result = $service->authenticatedClient($credential);

        // Assert
        $this->assertSame(
            ['access_token' => 'refreshed-access-token'],
            $result->getAccessToken(),
        );
    }

    public function test_authenticated_client_refreshes_the_access_token_when_expiration_is_missing(): void
    {
        // Arrange
        $now = now()->startOfSecond();
        $this->travelTo($now);

        $user = User::factory()->coach()->create();
        $credential = $user->googleCredential()->create([
            'access_token' => 'stored-access-token',
            'refresh_token' => 'stored-refresh-token',
            'google_sub' => 'google-account-123',
            'expires_at' => null,
            'calendar_id' => 'primary',
            'connected_at' => $now,
        ]);

        $client = Mockery::mock(Client::class)->makePartial();
        foreach ([
            'execute',
            'fetchAccessTokenWithRefreshToken',
            'fetchAccessTokenWithAuthCode',
            'verifyIdToken',
        ] as $method) {
            $client->shouldReceive($method)
                ->byDefault()
                ->andThrow(new \RuntimeException(
                    "Google Clientの{$method}にモックが設定されていません。",
                ));
        }

        $client->shouldReceive('fetchAccessTokenWithRefreshToken')
            ->once()
            ->with('stored-refresh-token')
            ->andReturn([
                'access_token' => 'refreshed-access-token',
                'expires_in' => 3600,
            ]);

        $service = new GoogleOAuthService($client);

        // Act
        $result = $service->authenticatedClient($credential);

        // Assert
        $this->assertSame($client, $result);
        $this->assertSame(
            ['access_token' => 'refreshed-access-token'],
            $result->getAccessToken(),
        );

        $updatedCredential = $credential->fresh();
        $this->assertSame('refreshed-access-token', $updatedCredential->access_token);
        $this->assertSame(
            $now->copy()->addSeconds(3600)->toDateTimeString(),
            $updatedCredential->expires_at->toDateTimeString(),
        );
    }

    public function test_authenticated_client_throws_when_the_refresh_token_is_missing(): void
    {
        // Arrange
        $credential = new GoogleCredential([
            'access_token' => 'stored-access-token',
            'expires_at' => now()->subHour(),
        ]);

        $client = Mockery::mock(Client::class)->makePartial();
        foreach ([
            'execute',
            'fetchAccessTokenWithRefreshToken',
            'fetchAccessTokenWithAuthCode',
            'verifyIdToken',
        ] as $method) {
            $client->shouldReceive($method)
                ->byDefault()
                ->andThrow(new \RuntimeException(
                    "Google Clientの{$method}にモックが設定されていません。",
                ));
        }

        $client->shouldNotReceive('fetchAccessTokenWithRefreshToken');

        $service = new GoogleOAuthService($client);

        // Assert
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('リフレッシュトークンがありません。');

        // Act
        $service->authenticatedClient($credential);
    }

    public function test_authenticated_client_throws_when_the_refresh_token_is_empty(): void
    {
        // Arrange
        $credential = new GoogleCredential([
            'access_token' => 'stored-access-token',
            'refresh_token' => '',
            'expires_at' => now()->subHour(),
        ]);

        $client = Mockery::mock(Client::class)->makePartial();
        foreach ([
            'execute',
            'fetchAccessTokenWithRefreshToken',
            'fetchAccessTokenWithAuthCode',
            'verifyIdToken',
        ] as $method) {
            $client->shouldReceive($method)
                ->byDefault()
                ->andThrow(new \RuntimeException(
                    "Google Clientの{$method}にモックが設定されていません。",
                ));
        }

        $client->shouldNotReceive('fetchAccessTokenWithRefreshToken');

        $service = new GoogleOAuthService($client);

        // Assert
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('リフレッシュトークンがありません。');

        // Act
        $service->authenticatedClient($credential);
    }

    public function test_authenticated_client_throws_when_the_refresh_response_contains_an_error(): void
    {
        // Arrange
        $credential = new GoogleCredential([
            'access_token' => 'stored-access-token',
            'refresh_token' => 'stored-refresh-token',
            'expires_at' => now()->subHour(),
        ]);

        $client = Mockery::mock(Client::class)->makePartial();
        foreach ([
            'execute',
            'fetchAccessTokenWithRefreshToken',
            'fetchAccessTokenWithAuthCode',
            'verifyIdToken',
        ] as $method) {
            $client->shouldReceive($method)
                ->byDefault()
                ->andThrow(new \RuntimeException(
                    "Google Clientの{$method}にモックが設定されていません。",
                ));
        }

        $client->shouldReceive('fetchAccessTokenWithRefreshToken')
            ->once()
            ->with('stored-refresh-token')
            ->andReturn([
                'access_token' => 'refreshed-access-token',
                'expires_in' => 3600,
                'error' => 'invalid_grant',
            ]);

        $service = new GoogleOAuthService($client);

        // Assert
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Googleのトークン取得に失敗しました。');

        // Act
        $service->authenticatedClient($credential);
    }

    public function test_authenticated_client_throws_when_the_refreshed_access_token_is_missing(): void
    {
        // Arrange
        $credential = new GoogleCredential([
            'access_token' => 'stored-access-token',
            'refresh_token' => 'stored-refresh-token',
            'expires_at' => now()->subHour(),
        ]);

        $tokens = [
            'expires_in' => 3600,
        ];

        $client = Mockery::mock(Client::class)->makePartial();
        foreach ([
            'execute',
            'fetchAccessTokenWithRefreshToken',
            'fetchAccessTokenWithAuthCode',
            'verifyIdToken',
        ] as $method) {
            $client->shouldReceive($method)
                ->byDefault()
                ->andThrow(new \RuntimeException(
                    "Google Clientの{$method}にモックが設定されていません。",
                ));
        }

        $client->shouldReceive('fetchAccessTokenWithRefreshToken')
            ->once()
            ->with('stored-refresh-token')
            ->andReturn($tokens);

        $service = new GoogleOAuthService($client);

        // Assert
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Googleのトークン取得に失敗しました。');

        // Act
        $service->authenticatedClient($credential);
    }

    public function test_authenticated_client_throws_when_the_refreshed_access_token_is_empty(): void
    {
        // Arrange
        $credential = new GoogleCredential([
            'access_token' => 'stored-access-token',
            'refresh_token' => 'stored-refresh-token',
            'expires_at' => now()->subHour(),
        ]);

        $tokens = [
            'access_token' => '',
            'expires_in' => 3600,
        ];

        $client = Mockery::mock(Client::class)->makePartial();
        foreach ([
            'execute',
            'fetchAccessTokenWithRefreshToken',
            'fetchAccessTokenWithAuthCode',
            'verifyIdToken',
        ] as $method) {
            $client->shouldReceive($method)
                ->byDefault()
                ->andThrow(new \RuntimeException(
                    "Google Clientの{$method}にモックが設定されていません。",
                ));
        }

        $client->shouldReceive('fetchAccessTokenWithRefreshToken')
            ->once()
            ->with('stored-refresh-token')
            ->andReturn($tokens);

        $service = new GoogleOAuthService($client);

        // Assert
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Googleのトークン取得に失敗しました。');

        // Act
        $service->authenticatedClient($credential);
    }

    public function test_authenticated_client_throws_when_the_refreshed_token_expiration_is_missing(): void
    {
        // Arrange
        $credential = new GoogleCredential([
            'access_token' => 'stored-access-token',
            'refresh_token' => 'stored-refresh-token',
            'expires_at' => now()->subHour(),
        ]);

        $tokens = [
            'access_token' => 'refreshed-access-token',
        ];

        $client = Mockery::mock(Client::class)->makePartial();
        foreach ([
            'execute',
            'fetchAccessTokenWithRefreshToken',
            'fetchAccessTokenWithAuthCode',
            'verifyIdToken',
        ] as $method) {
            $client->shouldReceive($method)
                ->byDefault()
                ->andThrow(new \RuntimeException(
                    "Google Clientの{$method}にモックが設定されていません。",
                ));
        }

        $client->shouldReceive('fetchAccessTokenWithRefreshToken')
            ->once()
            ->with('stored-refresh-token')
            ->andReturn($tokens);

        $service = new GoogleOAuthService($client);

        // Assert
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Googleのトークン有効期限が不正です。');

        // Act
        $service->authenticatedClient($credential);
    }

    public function test_authenticated_client_throws_when_the_refreshed_token_expiration_is_null(): void
    {
        // Arrange
        $credential = new GoogleCredential([
            'access_token' => 'stored-access-token',
            'refresh_token' => 'stored-refresh-token',
            'expires_at' => now()->subHour(),
        ]);

        $tokens = [
            'access_token' => 'refreshed-access-token',
            'expires_in' => null,
        ];

        $client = Mockery::mock(Client::class)->makePartial();
        foreach ([
            'execute',
            'fetchAccessTokenWithRefreshToken',
            'fetchAccessTokenWithAuthCode',
            'verifyIdToken',
        ] as $method) {
            $client->shouldReceive($method)
                ->byDefault()
                ->andThrow(new \RuntimeException(
                    "Google Clientの{$method}にモックが設定されていません。",
                ));
        }

        $client->shouldReceive('fetchAccessTokenWithRefreshToken')
            ->once()
            ->with('stored-refresh-token')
            ->andReturn($tokens);

        $service = new GoogleOAuthService($client);

        // Assert
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Googleのトークン有効期限が不正です。');

        // Act
        $service->authenticatedClient($credential);
    }

    public function test_authenticated_client_throws_when_the_refreshed_token_expiration_is_zero(): void
    {
        // Arrange
        $credential = new GoogleCredential([
            'access_token' => 'stored-access-token',
            'refresh_token' => 'stored-refresh-token',
            'expires_at' => now()->subHour(),
        ]);

        $tokens = [
            'access_token' => 'refreshed-access-token',
            'expires_in' => 0,
        ];

        $client = Mockery::mock(Client::class)->makePartial();
        foreach ([
            'execute',
            'fetchAccessTokenWithRefreshToken',
            'fetchAccessTokenWithAuthCode',
            'verifyIdToken',
        ] as $method) {
            $client->shouldReceive($method)
                ->byDefault()
                ->andThrow(new \RuntimeException(
                    "Google Clientの{$method}にモックが設定されていません。",
                ));
        }

        $client->shouldReceive('fetchAccessTokenWithRefreshToken')
            ->once()
            ->with('stored-refresh-token')
            ->andReturn($tokens);

        $service = new GoogleOAuthService($client);

        // Assert
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Googleのトークン有効期限が不正です。');

        // Act
        $service->authenticatedClient($credential);
    }

    public function test_authenticated_client_throws_when_the_refreshed_token_expiration_is_negative(): void
    {
        // Arrange
        $credential = new GoogleCredential([
            'access_token' => 'stored-access-token',
            'refresh_token' => 'stored-refresh-token',
            'expires_at' => now()->subHour(),
        ]);

        $tokens = [
            'access_token' => 'refreshed-access-token',
            'expires_in' => -1,
        ];

        $client = Mockery::mock(Client::class)->makePartial();
        foreach ([
            'execute',
            'fetchAccessTokenWithRefreshToken',
            'fetchAccessTokenWithAuthCode',
            'verifyIdToken',
        ] as $method) {
            $client->shouldReceive($method)
                ->byDefault()
                ->andThrow(new \RuntimeException(
                    "Google Clientの{$method}にモックが設定されていません。",
                ));
        }

        $client->shouldReceive('fetchAccessTokenWithRefreshToken')
            ->once()
            ->with('stored-refresh-token')
            ->andReturn($tokens);

        $service = new GoogleOAuthService($client);

        // Assert
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Googleのトークン有効期限が不正です。');

        // Act
        $service->authenticatedClient($credential);
    }

    public function test_authenticated_client_throws_when_the_refreshed_token_expiration_is_a_string(): void
    {
        // Arrange
        $credential = new GoogleCredential([
            'access_token' => 'stored-access-token',
            'refresh_token' => 'stored-refresh-token',
            'expires_at' => now()->subHour(),
        ]);

        $tokens = [
            'access_token' => 'refreshed-access-token',
            'expires_in' => '3600',
        ];

        $client = Mockery::mock(Client::class)->makePartial();
        foreach ([
            'execute',
            'fetchAccessTokenWithRefreshToken',
            'fetchAccessTokenWithAuthCode',
            'verifyIdToken',
        ] as $method) {
            $client->shouldReceive($method)
                ->byDefault()
                ->andThrow(new \RuntimeException(
                    "Google Clientの{$method}にモックが設定されていません。",
                ));
        }

        $client->shouldReceive('fetchAccessTokenWithRefreshToken')
            ->once()
            ->with('stored-refresh-token')
            ->andReturn($tokens);

        $service = new GoogleOAuthService($client);

        // Assert
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Googleのトークン有効期限が不正です。');

        // Act
        $service->authenticatedClient($credential);
    }

    public function test_authenticated_client_throws_when_the_refreshed_token_expiration_is_an_array(): void
    {
        // Arrange
        $credential = new GoogleCredential([
            'access_token' => 'stored-access-token',
            'refresh_token' => 'stored-refresh-token',
            'expires_at' => now()->subHour(),
        ]);

        $tokens = [
            'access_token' => 'refreshed-access-token',
            'expires_in' => [3600],
        ];

        $client = Mockery::mock(Client::class)->makePartial();
        foreach ([
            'execute',
            'fetchAccessTokenWithRefreshToken',
            'fetchAccessTokenWithAuthCode',
            'verifyIdToken',
        ] as $method) {
            $client->shouldReceive($method)
                ->byDefault()
                ->andThrow(new \RuntimeException(
                    "Google Clientの{$method}にモックが設定されていません。",
                ));
        }

        $client->shouldReceive('fetchAccessTokenWithRefreshToken')
            ->once()
            ->with('stored-refresh-token')
            ->andReturn($tokens);

        $service = new GoogleOAuthService($client);

        // Assert
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Googleのトークン有効期限が不正です。');

        // Act
        $service->authenticatedClient($credential);
    }

    public function test_authenticated_client_saves_the_refreshed_access_token_and_expiration(): void
    {
        // Arrange
        $now = now()->startOfSecond();
        $this->travelTo($now);

        $user = User::factory()->coach()->create();
        $credential = $user->googleCredential()->create([
            'access_token' => 'stored-access-token',
            'refresh_token' => 'stored-refresh-token',
            'google_sub' => 'google-account-123',
            'expires_at' => $now->copy()->subHour(),
            'calendar_id' => 'primary',
            'connected_at' => $now,
        ]);

        $tokens = [
            'access_token' => 'refreshed-access-token',
            'expires_in' => 3600,
        ];

        $client = Mockery::mock(Client::class)->makePartial();
        foreach ([
            'execute',
            'fetchAccessTokenWithRefreshToken',
            'fetchAccessTokenWithAuthCode',
            'verifyIdToken',
        ] as $method) {
            $client->shouldReceive($method)
                ->byDefault()
                ->andThrow(new \RuntimeException(
                    "Google Clientの{$method}にモックが設定されていません。",
                ));
        }

        $client->shouldReceive('fetchAccessTokenWithRefreshToken')
            ->once()
            ->with('stored-refresh-token')
            ->andReturn($tokens);

        $service = new GoogleOAuthService($client);

        // Act
        $service->authenticatedClient($credential);

        // Assert
        $this->assertDatabaseHas('google_credentials', [
            'id' => $credential->id,
            'access_token' => 'refreshed-access-token',
            'expires_at' => $now->copy()->addSeconds(3600)->toDateTimeString(),
        ]);
    }

    public function test_authenticated_client_preserves_the_existing_refresh_token_when_no_new_token_is_returned(): void
    {
        // Arrange
        $now = now()->startOfSecond();
        $this->travelTo($now);

        $user = User::factory()->coach()->create();
        $credential = $user->googleCredential()->create([
            'access_token' => 'stored-access-token',
            'refresh_token' => 'stored-refresh-token',
            'google_sub' => 'google-account-123',
            'expires_at' => $now->copy()->subHour(),
            'calendar_id' => 'primary',
            'connected_at' => $now,
        ]);

        $tokens = [
            'access_token' => 'refreshed-access-token',
            'expires_in' => 3600,
        ];

        $client = Mockery::mock(Client::class)->makePartial();
        foreach ([
            'execute',
            'fetchAccessTokenWithRefreshToken',
            'fetchAccessTokenWithAuthCode',
            'verifyIdToken',
        ] as $method) {
            $client->shouldReceive($method)
                ->byDefault()
                ->andThrow(new \RuntimeException(
                    "Google Clientの{$method}にモックが設定されていません。",
                ));
        }

        $client->shouldReceive('fetchAccessTokenWithRefreshToken')
            ->once()
            ->with('stored-refresh-token')
            ->andReturn($tokens);

        $service = new GoogleOAuthService($client);

        // Act
        $service->authenticatedClient($credential);

        // Assert
        $this->assertDatabaseHas('google_credentials', [
            'id' => $credential->id,
            'access_token' => 'refreshed-access-token',
            'refresh_token' => 'stored-refresh-token',
            'expires_at' => $now->copy()->addSeconds(3600)->toDateTimeString(),
        ]);
    }

    public function test_authenticated_client_saves_a_new_refresh_token_when_returned(): void
    {
        // Arrange
        $now = now()->startOfSecond();
        $this->travelTo($now);

        $user = User::factory()->coach()->create();
        $credential = $user->googleCredential()->create([
            'access_token' => 'stored-access-token',
            'refresh_token' => 'stored-refresh-token',
            'google_sub' => 'google-account-123',
            'expires_at' => $now->copy()->subHour(),
            'calendar_id' => 'primary',
            'connected_at' => $now,
        ]);

        $tokens = [
            'access_token' => 'refreshed-access-token',
            'refresh_token' => 'new-refresh-token',
            'expires_in' => 3600,
        ];

        $client = Mockery::mock(Client::class)->makePartial();
        foreach ([
            'execute',
            'fetchAccessTokenWithRefreshToken',
            'fetchAccessTokenWithAuthCode',
            'verifyIdToken',
        ] as $method) {
            $client->shouldReceive($method)
                ->byDefault()
                ->andThrow(new \RuntimeException(
                    "Google Clientの{$method}にモックが設定されていません。",
                ));
        }

        $client->shouldReceive('fetchAccessTokenWithRefreshToken')
            ->once()
            ->with('stored-refresh-token')
            ->andReturn($tokens);

        $service = new GoogleOAuthService($client);

        // Act
        $service->authenticatedClient($credential);

        // Assert
        $this->assertDatabaseHas('google_credentials', [
            'id' => $credential->id,
            'access_token' => 'refreshed-access-token',
            'refresh_token' => 'new-refresh-token',
            'expires_at' => $now->copy()->addSeconds(3600)->toDateTimeString(),
        ]);
    }
}
