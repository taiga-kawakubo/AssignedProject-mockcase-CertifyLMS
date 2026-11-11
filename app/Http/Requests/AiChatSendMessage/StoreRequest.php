<?php

declare(strict_types=1);

namespace App\Http\Requests\AiChatSendMessage;

use Illuminate\Foundation\Http\FormRequest;

/**
 * AI相談の受講生からのメッセージ送信の際のリクエスト
 */
class StoreRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'content' => ['required', 'string', 'max:2000'],
        ];
    }

    public function messages(): array
    {
        return [
            'content.required' => '質問を入力してください。',
            'content.string' => '質問は文字列で入力してください。',
            'content.max' => '質問は2000文字以内で入力してください。',
        ];
    }
}
