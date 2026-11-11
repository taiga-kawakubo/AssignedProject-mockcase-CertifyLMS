<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\AiChatMessageRole;
use App\Enums\AiChatMessageStatus;
use App\Enums\EnrollmentStatus;
use App\Models\Section;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * 固定の受講生に、教材からの相談と回答エラーを含む全般相談を用意する。
 */
class AiChatSeeder extends Seeder
{
    public function run(): void
    {
        $student = User::query()->where('email', 'student@certify-lms.test')->first();

        if ($student === null) {
            $this->command?->warn('AiChatSeeder: 固定の受講生が見つかりません。');

            return;
        }

        $section = Section::query()
            ->published()
            ->whereHas('chapter.part.certification.enrollments', fn ($query) => $query
                ->where('user_id', $student->id)
                ->where('status', EnrollmentStatus::Learning->value))
            ->orderBy('id')
            ->first();

        if ($section === null) {
            $this->command?->warn('AiChatSeeder: 固定の受講生が学習中の公開教材が見つかりません。');

            return;
        }

        $this->seedConversation(
            $student,
            '教材相談：'.$section->title,
            $section->id,
            'この節を復習するときは、どのように要点をまとめればよいですか？',
            '重要な用語を3つ選び、それぞれを自分の言葉で説明してみましょう。',
            AiChatMessageStatus::Completed,
        );

        $this->seedConversation(
            $student,
            '全般相談：学習計画の立て方',
            null,
            '仕事のある日に、学習時間を確保するコツを教えてください。',
            '回答を取得できませんでした。もう一度お試しください。',
            AiChatMessageStatus::Error,
        );
    }

    private function seedConversation(
        User $student,
        string $title,
        ?string $sectionId,
        string $question,
        string $answer,
        AiChatMessageStatus $status,
    ): void {
        DB::transaction(function () use ($student, $title, $sectionId, $question, $answer, $status): void {
            $conversation = $student->aiChatConversations()->firstOrCreate([
                'title' => $title,
                'section_id' => $sectionId,
            ]);

            if (! $conversation->wasRecentlyCreated) {
                return;
            }

            $answerAt = now()->subDay();
            $questionAt = $answerAt->copy()->subMinute();

            $conversation->messages()->make([
                'role' => AiChatMessageRole::User,
                'content' => $question,
                'status' => AiChatMessageStatus::Completed,
            ])->forceFill(['created_at' => $questionAt, 'updated_at' => $questionAt])->save();

            $conversation->messages()->make([
                'role' => AiChatMessageRole::Assistant,
                'content' => $answer,
                'status' => $status,
            ])->forceFill(['created_at' => $answerAt, 'updated_at' => $answerAt])->save();

            $conversation->update(['last_message_at' => $answerAt]);
        });
    }
}
