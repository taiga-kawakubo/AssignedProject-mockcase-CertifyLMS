<?php

declare(strict_types=1);

namespace App\Http\Requests\AiChat;

use Illuminate\Foundation\Http\FormRequest;

/**
 * AI相談の会話のタイトルを更新する際のリクエスト。
 */
class UpdateRequest extends FormRequest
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
            'title' => ['required', 'string', 'max:100'],
        ];
    }

    public function messages(): array
    {
        return [
            'title.required' => 'Chatのタイトルを入力してください。',
            'title.string' => 'Chatのタイトルは文字列で入力してください。',
            'title.max' => 'Chatのタイトルは100文字以内で入力してください。',
        ];
    }
}
