<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gpt_inbox_retries', function (Blueprint $table): void {
            $table->foreignId('inbox_conversation_id')->primary()->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('boundary_message_id');
            $table->unsignedInteger('provider_version');
            $table->unsignedTinyInteger('failures');
            $table->timestamp('retry_at')->nullable();
            $table->timestamp('expires_at');
            $table->unsignedBigInteger('permanent_message_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gpt_inbox_retries');
    }
};
