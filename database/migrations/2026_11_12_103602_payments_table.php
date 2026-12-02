<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 追加面談パックの購入1件ごとに、決済の状態と購入時点の条件を保存する。
     */
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('user_id')->constrained()->restrictOnDelete();
            $table->foreignUlid('meeting_pack_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status', 20)->default('pending');
            // パックの変更後も当時の条件を確認できるよう、金額（円）と面談回数を保存する。
            $table->unsignedInteger('amount');
            $table->unsignedInteger('quantity');
            // Stripeでのセッション発行までは未設定とし、発行後は1つの購入にだけ紐づける。
            $table->string('stripe_checkout_session_id')->nullable()->unique();
            // 支払いが成立した日時を記録する。保留・失敗の購入では未設定。
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payments');
    }
};
