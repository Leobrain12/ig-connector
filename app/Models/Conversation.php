<?php

namespace App\Models;

use App\Enums\MessagingWindow;
use Database\Factories\ConversationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A dialog between a connected Instagram account and one Instagram user.
 */
#[Fillable([
    'instagram_account_id',
    'igsid',
    'name',
    'username',
    'avatar_url',
    'bitrix_chat_id',
    'last_customer_activity_at',
    'profile_synced_at',
])]
class Conversation extends Model
{
    /** @use HasFactory<ConversationFactory> */
    use HasFactory, HasUuids;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'bitrix_chat_id' => 'integer',
            'last_customer_activity_at' => 'datetime',
            'profile_synced_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<InstagramAccount, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(InstagramAccount::class, 'instagram_account_id');
    }

    /**
     * @return HasMany<Message, $this>
     */
    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }

    /**
     * Which Instagram messaging window the conversation is in right now.
     *
     * The window is counted from the last message of the customer; replies of the
     * business do not extend it.
     */
    public function messagingWindow(): MessagingWindow
    {
        if ($this->last_customer_activity_at === null) {
            return MessagingWindow::Closed;
        }

        $standardEndsAt = $this->last_customer_activity_at
            ->copy()
            ->addHours((int) config('connector.instagram.standard_window_hours'));

        if (now()->lessThan($standardEndsAt)) {
            return MessagingWindow::Standard;
        }

        $humanAgentEndsAt = $this->last_customer_activity_at
            ->copy()
            ->addDays((int) config('connector.instagram.human_agent.window_days'));

        if (config('connector.instagram.human_agent.enabled') && now()->lessThan($humanAgentEndsAt)) {
            return MessagingWindow::HumanAgent;
        }

        return MessagingWindow::Closed;
    }

    /**
     * Name of the cache lock that serialises everything written to this dialog.
     */
    public static function lockName(string $instagramAccountId, string $igsid): string
    {
        return "conversation:{$instagramAccountId}:{$igsid}";
    }

    public function profileUrl(): ?string
    {
        return $this->username ? "https://www.instagram.com/{$this->username}" : null;
    }
}
