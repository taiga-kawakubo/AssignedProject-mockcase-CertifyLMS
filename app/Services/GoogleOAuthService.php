<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\GoogleCredential;
use Google\Client;
use Google\Service\Calendar;
use GuzzleHttp\Client as GuzzleClient;
use RuntimeException;

/**
 * Google連携の認可URL生成・認可コード交換・認証済みClientの準備を担当する。
 * アクセストークンの期限が近い場合は更新し、資格情報へ保存する。
 */
class GoogleOAuthService
{
    private Client $client;

    public function __construct(Client $client)
    {
        $this->client = $client;
    }

    private function createClient(): Client
    {
        $client = $this->client;

        $client->setClientId(
            config('services.google.client_id')
        );

        $client->setClientSecret(
            config('services.google.client_secret')
        );

        $client->setRedirectUri(
            config('services.google.redirect_uri')
        );

        $client->setScopes([
            'openid',
            Calendar::CALENDAR_FREEBUSY,
            Calendar::CALENDAR_EVENTS,
        ]);

        $client->setAccessType('offline');

        $client->setHttpClient(new GuzzleClient([
            'connect_timeout' => 3.0,
            'timeout' => 10.0,
            'http_errors' => false,
        ]));

        return $client;
    }

    public function authorizationUrl(string $state): string
    {
        $client = $this->createClient();

        $client->setState($state);
        // 連携解除後の再連携でもリフレッシュトークンを取得できるよう、再同意を求める。
        $client->setPrompt('consent');

        return $client->createAuthUrl();
    }

    public function exchangeCode(string $code): array
    {
        $client = $this->createClient();

        $tokens = $client->fetchAccessTokenWithAuthCode($code);

        if (
            ! is_array($tokens)
            || isset($tokens['error'])
            || ! is_string($tokens['access_token'] ?? null)
            || $tokens['access_token'] === ''
        ) {
            throw new RuntimeException('Googleのトークン取得に失敗しました。');
        }

        $scope = $tokens['scope'] ?? null;

        if (! is_string($scope)) {
            throw new RuntimeException('Googleの権限を確認できませんでした。');
        }

        $grantedScopes = explode(' ', trim($scope));

        if (
            ! in_array(Calendar::CALENDAR_FREEBUSY, $grantedScopes, true)
            || ! in_array(Calendar::CALENDAR_EVENTS, $grantedScopes, true)
        ) {
            throw new RuntimeException('必要なGoogleカレンダーの権限がありません。');
        }

        $expiresIn = $tokens['expires_in'] ?? null;

        if (! is_int($expiresIn) || $expiresIn <= 0) {
            throw new RuntimeException('Googleのトークン有効期限が不正です。');
        }

        $idToken = $tokens['id_token'] ?? null;

        if (! is_string($idToken) || $idToken === '') {
            throw new RuntimeException('GoogleのIDトークンを取得できませんでした。');
        }

        $payload = $client->verifyIdToken($idToken);

        if (! is_array($payload)) {
            throw new RuntimeException('GoogleのIDトークンが無効です。');
        }

        $subject = $payload['sub'] ?? null;
        if (! is_string($subject) || $subject === '') {
            throw new RuntimeException('Googleアカウントを識別できませんでした。');
        }

        $tokens['google_sub'] = $subject;

        return $tokens;
    }

    public function authenticatedClient(GoogleCredential $credential): Client
    {
        $client = $this->createClient();

        // 通信中に期限が切れる可能性があるため比較対象を現在時刻の１分後とする。
        $needsRefresh = $credential->expires_at === null
            || $credential->expires_at->lessThanOrEqualTo(now()->addMinute());

        if ($needsRefresh) {
            $refreshToken = $credential->refresh_token;

            if (! is_string($refreshToken) || $refreshToken === '') {
                throw new RuntimeException('リフレッシュトークンがありません。');
            }

            $tokens = $client->fetchAccessTokenWithRefreshToken(
                $refreshToken
            );

            if (
                ! is_array($tokens)
                || isset($tokens['error'])
                || ! is_string($tokens['access_token'] ?? null)
                || $tokens['access_token'] === ''
            ) {
                throw new RuntimeException('Googleのトークン取得に失敗しました。');
            }

            $expiresIn = $tokens['expires_in'] ?? null;

            if (! is_int($expiresIn) || $expiresIn <= 0) {
                throw new RuntimeException('Googleのトークン有効期限が不正です。');
            }

            $updates = [
                'access_token' => $tokens['access_token'],
                'expires_at' => now()->addSeconds($expiresIn),
            ];

            $newRefreshToken = $tokens['refresh_token'] ?? null;

            if (is_string($newRefreshToken) && $newRefreshToken !== '') {
                $updates['refresh_token'] = $newRefreshToken;
            }

            $credential->update($updates);
        }

        $client->setAccessToken([
            'access_token' => $credential->access_token,
        ]);

        return $client;
    }
}
