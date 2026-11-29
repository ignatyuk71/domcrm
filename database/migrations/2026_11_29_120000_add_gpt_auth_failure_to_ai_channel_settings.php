<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_channel_settings', function (Blueprint $table) {
            $table->timestamp('gpt_auth_failed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('ai_channel_settings', function (Blueprint $table) {
            $table->dropColumn('gpt_auth_failed_at');
        });
    }
};
