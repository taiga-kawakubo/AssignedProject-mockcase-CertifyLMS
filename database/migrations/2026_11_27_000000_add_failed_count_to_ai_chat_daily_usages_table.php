<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_chat_daily_usages', function (Blueprint $table) {
            $table->unsignedInteger('failed_count')->default(0)->after('success_count');
        });
    }

    public function down(): void
    {
        Schema::table('ai_chat_daily_usages', function (Blueprint $table) {
            $table->dropColumn('failed_count');
        });
    }
};
