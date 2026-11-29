<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inbox_messages', function (Blueprint $table) {
            // NULL позначає історію, для якої зберігся лише загальний лічильник діалогу.
            $table->boolean('operator_unread')->nullable();
        });

        Schema::table('inbox_messages', function (Blueprint $table) {
            $table->index(['inbox_conversation_id', 'sent_at', 'id'], 'inbox_messages_timeline_index');
            $table->index(['inbox_conversation_id', 'operator_unread', 'id'], 'inbox_messages_operator_unread_index');
        });
    }

    public function down(): void
    {
        Schema::table('inbox_messages', function (Blueprint $table) {
            $table->dropIndex('inbox_messages_timeline_index');
            $table->dropIndex('inbox_messages_operator_unread_index');
        });

        Schema::table('inbox_messages', function (Blueprint $table) {
            $table->dropColumn('operator_unread');
        });
    }
};
