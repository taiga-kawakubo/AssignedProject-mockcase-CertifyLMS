<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('google_credentials', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('user_id')
                ->unique()
                ->constrained()
                ->cascadeOnDelete();
            $table->text('access_token');
            $table->text('refresh_token');
            $table->string('google_sub', 255);
            $table->string('calendar_id', 255)->default('primary');

            $table->dateTime('expires_at')->nullable();
            $table->dateTime('connected_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('google_credentials');
    }
};
