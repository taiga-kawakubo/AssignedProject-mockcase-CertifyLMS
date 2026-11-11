<?php

declare(strict_types=1);

namespace App\Http\Requests\AiChat;

use Illuminate\Foundation\Http\FormRequest;

/**
 * AI相談の会話を作成する際のリクエスト。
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
            'message' => ['nullable', 'string', 'max:2000'],
            'section_id' => ['nullable', 'ulid', 'exists:sections,id'],
        ];
    }

    public function messages(): array
    {
        return [
            'message.string' => '質問は文字列で入力してください。',
            'message.max' => '質問は2000文字以内で入力してください。',
        ];
    }
}
