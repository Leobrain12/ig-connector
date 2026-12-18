<?php

namespace App\Actions\Instagram;

use App\Enums\MessageDirection;
use App\Enums\MessageSource;
use App\Enums\MessageStatus;
use App\Exceptions\BitrixApiException;
use App\Models\Conversation;
use App\Models\InstagramAccount;
use App\Models\Message;
use App\Support\InstagramPayload;
use Illuminate\Support\Facades\Cache;

/**
 * Handles a message an Instagram user sent to a connected account.
 *
 * Meta repeats a notification until it is acknowledged, so a message already handed to
 * Bitrix24 is ignored, while one that was stored but not handed over is tried again.
 */
class ReceiveCustomerMessage
{
    public function __construct(
        private readonly SyncConversationProfile $syncProfile,
        private readonly PushMessageToBitrix $push,
    ) {}

    /**
     * @param  array<string, mixed>  $messaging  One item of `entry.messaging`.
     *
     * @throws BitrixApiException
     */
    public function handle(InstagramAccount $account, array $messaging): void
    {
        $igsid = data_get($messaging, 'sender.id');
        $mid = data_get($messaging, 'message.mid');

        if (blank($igsid) || blank($mid) || data_get($messaging, 'message.is_deleted')) {
            return;
        }

        Cache::lock(Conversation::lockName($account->id, (string) $igsid), 120)->block(
            30,
            fn () => $this->store($account, (string) $igsid, (string) $mid, $messaging),
        );
    }

    /**
     * @param  array<string, mixed>  $messaging
     */
    private function store(InstagramAccount $account, string $igsid, string $mid, array $messaging): void
    {
        $message = Message::query()->where('mid', $mid)->first();

        if ($message?->status === MessageStatus::Delivered) {
            return;
        }

        if ($message === null) {
            $conversation = Conversation::firstOrCreate([
                'instagram_account_id' => $account->id,
                'igsid' => $igsid,
            ]);
            $sentAt = InstagramPayload::sentAt($messaging);

            if ($conversation->last_customer_activity_at === null || $sentAt->greaterThan($conversation->last_customer_activity_at)) {
                $conversation->update(['last_customer_activity_at' => $sentAt]);
            }

            $text = InstagramPayload::text($messaging);
            $message = $conversation->messages()->create([
                'mid' => $mid,
                'direction' => MessageDirection::Inbound,
                'source' => MessageSource::Customer,
                'text' => $text,
                'text_hash' => Message::hashText($text),
                'attachments' => InstagramPayload::attachments($messaging),
                'status' => MessageStatus::Pending,
                'sent_at' => $sentAt,
            ]);
        }

        $this->syncProfile->handle($message->conversation);
        $this->push->handle($message);
    }
}
