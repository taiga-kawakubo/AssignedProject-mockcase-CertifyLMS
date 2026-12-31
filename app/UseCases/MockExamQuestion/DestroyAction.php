<?php

declare(strict_types=1);

namespace App\UseCases\MockExamQuestion;

use App\Models\MockExamQuestion;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * 模試問題を削除するユースケース。
 *
 * 過去の MockExamAnswer から参照されている場合は外部キー制約(restrictOnDelete)で削除が阻止される
 * ため、採点済セッションの整合性は DB レベルで保護される。
 * 回答履歴がある場合は削除せず、HTTP 409で理由を案内する。
 * 外部キー制約でも、回答履歴から参照される問題の削除を防止する。
 */
final class DestroyAction
{
    public function __invoke(MockExamQuestion $question): void
    {
        $hasAnswer = $question->answers()->exists();
        if ($hasAnswer) {
            throw new ConflictHttpException('この問題は受験者の回答履歴で使用されているため、削除できません。');
        }

        DB::transaction(fn () => $question->delete());
    }
}
