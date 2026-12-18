<?php

namespace App\Models;

use App\Enums\MessageDirection;
use App\Enums\MessageSource;
use App\Enums\MessageStatus;
use Database\Factories\MessageFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One message of a conversation, whatever side it came from.
 *
 * @property list<array{type: string, url: string|null}>|null $attachments
 */
#[Fillable([
    'conversation_id',
    'mid',
    'echo_mid',
    'direction',
    'source',
    'bitrix_message_id',
    'bitrix_push_attempts',
    'bitrix_pushed_at',
    'bitrix_lacks_files',
    'text',
    'text_hash',
    'attachments',
    'status',
    'error',
    'sent_at',
])]
class Message extends Model
{
    /** @use HasFactory<MessageFactory> */
    use HasFactory, HasUuids;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'direction' => MessageDirection::class,
            'source' => MessageSource::class,
            'status' => MessageStatus::class,
            'bitrix_message_id' => 'integer',
            'bitrix_push_attempts' => 'integer',
            'bitrix_pushed_at' => 'datetime',
            'bitrix_lacks_files' => 'boolean',
            'text' => 'encrypted',
            'attachments' => 'encrypted:array',
            'sent_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Conversation, $this>
     */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    /**
     * Stable fingerprint of a message text, used to recognise the same text
     * coming back from the other side while the text itself stays encrypted.
     */
    public static function hashText(string $text): string
    {
        return hash('sha256', mb_strtolower(trim(preg_replace('/\s+/u', ' ', $text) ?? $text)));
    }
}
