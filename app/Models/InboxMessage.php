<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InboxMessage extends Model
{
    protected $fillable = [
        'inbox_conversation_id',
        'direction',
        'sender',
        'external_message_id',
        'text',
        'attachments',
        'context',
        'sent_at',
        'operator_unread',
    ];

    protected $casts = [
        'attachments' => 'array',
        'context' => 'array',
        'sent_at' => 'datetime',
        'operator_unread' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $message): void {
            $message->operator_unread ??= $message->direction === 'in';
        });
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(InboxConversation::class, 'inbox_conversation_id');
    }
}
