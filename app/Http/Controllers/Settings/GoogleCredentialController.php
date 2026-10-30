<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Services\GoogleOAuthService;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Googleカレンダーとの連携処理を行う。
 *
 * `redirect` セッションを保存し、そのセッションに基づく認証用のurlの発行し、そのurlへ遷移する。
 * `callback` redirect でユーザーが認証の許可をした後、GoogleCalendarとの連携を行う。
 */
class GoogleCredentialController extends Controller
{
    public function redirect(
        Request $request,
        GoogleOAuthService $oauthService,
    ): RedirectResponse {
        $user = $request->user();

        abort_unless($user?->role === UserRole::Coach, 403);

        $state = Str::random(64);

        $request->session()->put('google_calendar_oauth', [
            'state' => $state,
            'created_at' => now()->timestamp,
            'user_id' => $user->id,
        ]);

        $url = $oauthService->authorizationUrl($state);

        return redirect()->away($url);
    }

    public function callback(
        Request $request,
        GoogleOAuthService $oauthService
    ): RedirectResponse {

        $user = $request->user();

        abort_unless($user?->role === UserRole::Coach, 403);

        $pending = $request->session()->pull('google_calendar_oauth');

        $receivedState = $request->query('state');

        $code = $request->query('code');

        abort_unless(is_array($pending), 403);

        abort_unless(
            ($pending['user_id'] ?? null) === $user->id,
            403
        );

        $expectedState = $pending['state'] ?? null;

        abort_unless(
            is_string($expectedState)
            && $expectedState !== ''
            && is_string($receivedState)
            && $receivedState !== '',
            403
        );

        abort_unless(
            hash_equals($expectedState, $receivedState),
            403
        );

        $createdAt = $pending['created_at'] ?? null;
        $nowTimestamp = now()->timestamp;

        // 連携開始からcallbackでの確認までを10分以内に制限する。
        // Googleの許可画面で操作する余裕を確保しつつ、古い連携開始情報が長時間使われることを防ぐためのアプリ側の期限。
        abort_unless(
            is_int($createdAt)
            && $createdAt <= $nowTimestamp
            && $nowTimestamp - $createdAt <= 600,
            403
        );

        if ($request->query('error') !== null) {
            return redirect()
                ->route('settings.availability.index')
                ->with('error', 'Googleカレンダーの連携を完了できませんでした。');
        }

        abort_unless(
            is_string($code) && $code !== '',
            400
        );

        try {
            $tokens = $oauthService->exchangeCode($code);
        } catch (\Exception $e) {
            report($e);

            return redirect()
                ->route('settings.availability.index')
                ->with('error', 'Googleカレンダーの連携を完了できませんでした。');
        }

        // リフレッシュトークンが存在しない場合、同じGoogleアカウントの保存済みトークンを変わりに使用する処理。
        $refreshToken = $tokens['refresh_token'] ?? null;
        $existingCredential = $user->googleCredential;
        $googleSub = $tokens['google_sub'];

        $sameGoogleAccount = $existingCredential !== null
            && $existingCredential->google_sub === $googleSub;

        if (! is_string($refreshToken) || $refreshToken === '') {
            if ($sameGoogleAccount === true) {
                $existingRefreshToken = $existingCredential->refresh_token;

                if (
                    is_string($existingRefreshToken)
                    && $existingRefreshToken !== ''
                ) {
                    $refreshToken = $existingRefreshToken;
                }
            }
        }

        if (! is_string($refreshToken) || $refreshToken === '') {
            return redirect()
                ->route('settings.availability.index')
                ->with('error', 'Googleカレンダーの連携を完了できませんでした。');
        }

        // Googleカレンダーの連携情報を保存する
        try {
            $expiresAt = now()->addSeconds($tokens['expires_in']);

            $user->googleCredential()->updateOrCreate(
                [],
                [
                    'access_token' => $tokens['access_token'],
                    'refresh_token' => $refreshToken,
                    'google_sub' => $googleSub,
                    'expires_at' => $expiresAt,
                    'calendar_id' => 'primary',
                    'connected_at' => now(),
                ],
            );
        } catch (QueryException $e) {
            logger()->error('Googleカレンダー連携情報の保存に失敗しました。', [
                'user_id' => $user->id,
            ]);

            return redirect()
                ->route('settings.availability.index')
                ->with('error', 'Googleカレンダーの連携情報を保存できませんでした。');
        }

        return redirect()
            ->route('settings.availability.index')
            ->with('success', 'Googleカレンダーを連携しました。');
    }

    public function destroy(Request $request): RedirectResponse
    {
        $user = $request->user();

        abort_unless($user?->role === UserRole::Coach, 403);

        try {
            $user->googleCredential()->delete();
        } catch (QueryException $e) {
            logger()->error('Googleカレンダー連携情報の削除に失敗しました。', [
                'user_id' => $user->id,
            ]);

            return redirect()
                ->route('settings.availability.index')
                ->with('error', 'Googleカレンダーの連携を解除できませんでした。');
        }

        $request->session()->forget('google_calendar_oauth');

        return redirect()
            ->route('settings.availability.index')
            ->with('success', 'Googleカレンダーの連携を解除しました。');
    }
}
