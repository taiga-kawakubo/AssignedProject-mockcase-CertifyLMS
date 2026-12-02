<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 日本時間の送信日ごとに、成功回数と処理中の送信枠を保存する。
     * 会話から独立して実績を保持し、会話削除後も利用回数を管理する。
     */
    public function up(): void
    {
        Schema::create('ai_chat_daily_usages', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('user_id')->constrained('users');
            $table->date('usage_date');
            $table->unsignedInteger('success_count')->default(0);
            $table->unsignedInteger('reserved_count')->default(0);
            $table->timestamps();

            $table->unique(['user_id', 'usage_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_chat_daily_usages');
    }
};
