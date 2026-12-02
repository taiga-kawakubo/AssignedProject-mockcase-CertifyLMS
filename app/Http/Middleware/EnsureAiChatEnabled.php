<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureAiChatEnabled
{
    /**
     * AI相談が無効な場合は403で終了し、有効な場合は次の処理へ渡す。
     */
    public function handle(Request $request, Closure $next): Response
    {

        $AiChatEnable = config('ai-chat.enabled');

        if ($AiChatEnable === false) {
            abort(403);
        }

        return $next($request);
    }
}
