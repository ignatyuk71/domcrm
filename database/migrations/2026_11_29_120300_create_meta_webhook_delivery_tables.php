<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('meta_webhook_batches', function (Blueprint $table) {
            $table->id();
            $table->string('checksum', 64)->unique();
            $table->longText('payload')->nullable();
            $table->timestamp('received_at');
        });

        Schema::create('meta_webhook_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('batch_id')->index()->constrained('meta_webhook_batches');
            $table->string('event_key', 64)->unique();
            $table->string('kind', 12);
            $table->unsignedInteger('entry_index');
            $table->unsignedInteger('event_index');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('available_at');
            $table->uuid('lease_token')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->string('last_error')->nullable();
            $table->index(['processed_at', 'failed_at', 'available_at', 'id'], 'meta_webhook_events_due_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('meta_webhook_events');
        Schema::dropIfExists('meta_webhook_batches');
    }
};
