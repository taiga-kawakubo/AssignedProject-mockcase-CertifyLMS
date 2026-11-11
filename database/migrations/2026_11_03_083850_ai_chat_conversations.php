<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 会話の所有者、タイトル、相談を始めた教材の紐づけを保存する。
     */
    public function up(): void
    {
        Schema::create('ai_chat_conversations', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('user_id')->constrained('users');
            $table->string('title', 100);
            $table->timestamp('title_manually_edited_at')->nullable();
            $table->timestamp('last_message_at')->nullable();
            $table->foreignUlid('enrollment_id')->nullable()->constrained('enrollments');
            $table->foreignUlid('section_id')->nullable()->constrained('sections');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_chat_conversations');
    }
};
