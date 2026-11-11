<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\AiChatConversation;
use App\Models\User;

/**
 * AI相談の会話に対する認可ルール。
 *
 * 一覧の閲覧と会話の作成は、学習中の受講生に許可する。
 * 会話の詳細閲覧、タイトル変更、削除、メッセージ送信は、
 * 学習中の受講生かつ対象会話の所有者に許可する。
 */
class AiChatConversationPolicy
{
    public function viewAny(User $auth): bool
    {
        return $auth->role === UserRole::Student
            && $auth->status === UserStatus::InProgress;
    }

    public function create(User $auth): bool
    {
        return $auth->role === UserRole::Student
            && $auth->status === UserStatus::InProgress;
    }

    public function view(User $auth, AiChatConversation $conversation): bool
    {
        return $auth->role === UserRole::Student
            && $auth->status === UserStatus::InProgress
            && $auth->id === $conversation->user_id;
    }

    public function update(User $auth, AiChatConversation $conversation): bool
    {
        return $auth->role === UserRole::Student
            && $auth->status === UserStatus::InProgress
            && $auth->id === $conversation->user_id;
    }

    public function delete(User $auth, AiChatConversation $conversation): bool
    {
        return $auth->role === UserRole::Student
            && $auth->status === UserStatus::InProgress
            && $auth->id === $conversation->user_id;
    }

    public function store(User $auth, AiChatConversation $conversation): bool
    {
        return $auth->role === UserRole::Student
            && $auth->status === UserStatus::InProgress
            && $auth->id === $conversation->user_id;
    }
}
