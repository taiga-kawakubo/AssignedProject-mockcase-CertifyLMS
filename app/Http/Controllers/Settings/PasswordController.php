<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Actions\Fortify\UpdateUserPassword;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * ログインユーザー本人のパスワード更新を扱うController。
 * 入力検証と更新は、Fortifyの既存Actionへ委譲する。
 */
class PasswordController extends Controller
{
    public function update(Request $request, UpdateUserPassword $action): RedirectResponse
    {
        $action->update(
            $request->user(),
            $request->only([
                'current_password',
                'password',
                'password_confirmation',
            ]),
        );

        return redirect()
            ->route('settings.profile.index', [
                'tab' => 'password',
            ])
            ->with('success', 'パスワードを変更しました。');
    }
}
