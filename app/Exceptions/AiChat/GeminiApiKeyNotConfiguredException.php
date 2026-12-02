<?php

declare(strict_types=1);

namespace App\Exceptions\AiChat;

use RuntimeException;

/**
 * Gemini APIキーが未設定のため、リクエストを送信できない場合の例外。
 *
 * AI相談の送信処理では、この例外を検出してAPIキーの設定を案内する。
 */
class GeminiApiKeyNotConfiguredException extends RuntimeException {}
