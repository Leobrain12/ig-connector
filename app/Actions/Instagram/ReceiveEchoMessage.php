<?php

namespace App\Actions\Instagram;

use App\Enums\MessageDirection;
use App\Enums\MessageSource;
use App\Enums\MessageStatus;
use App\Exceptions\BitrixApiException;
use App\Models\Conversation;
use App\Models\InstagramAccount;
use App\Models\Message;
use App\Support\InstagramMessageId;
use App\Support\InstagramPayload;
use Illuminate\Support\Facades\Cache;

/**
 * Handles an echo: a notification about a message the business itself sent.
 *
 * An echo of a reply sent from Bitrix24 through this connector reports a message that is
 * already in the chat and is ignored. Any other echo is a reply written elsewhere (usually
 * the Instagram app) and is shown in the Bitrix24 chat so that the whole dialog is visible.
 *
 * The dialog lock is the one operator replies are sent under: an echo that arrives before
 * the reply is stored waits for it instead of being mistaken for a foreign message.
 */
class ReceiveEchoMessage
{
    /**
     * How long a reply sent from Bitrix24 waits for its echo: Meta may deliver the
     * notification long after the message itself.
     */
    private const int ECHO_WAIT_HOURS = 48;

    /**
     * How soon after a reply was sent an echo with its text is taken for the echo of that
     * reply when the ids say nothing.
     */
    private const int SAME_TEXT_SECONDS = 120;

    public function __construct(
        private readonly SyncConversationProfile $syncProfile,
        private readonly PushMessageToBitrix $push,
    ) {}

    /**
     * @param  array<string, mixed>  $messaging  One item of `entry.messaging` with `message.is_echo`.
     *
     * @throws BitrixApiException
     */
    public function handle(InstagramAccount $account, array $messaging): void
    {
        $igsid = data_get($messaging, 'recipient.id');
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
        $message = Message::query()->where('mid', $mid)->orWhere('echo_mid', $mid)->first();

        if ($message !== null && ($message->source !== MessageSource::InstagramApp || $message->status !== MessageStatus::Pending)) {
            return;
        }

        if ($message === null) {
            $conversation = Conversation::firstOrCreate([
                'instagram_account_id' => $account->id,
                'igsid' => $igsid,
            ]);

            $text = InstagramPayload::text($messaging);
            $reply = $this->findEchoedReply($conversation, $mid, $text);

            if ($reply !== null) {
                $reply->update(['echo_mid' => $mid]);

                return;
            }

            $message = $conversation->messages()->create([
                'mid' => $mid,
                'direction' => MessageDirection::Outbound,
                'source' => MessageSource::InstagramApp,
                'text' => $text,
                'text_hash' => Message::hashText($text),
                'attachments' => InstagramPayload::attachments($messaging),
                'status' => MessageStatus::Pending,
                'sent_at' => InstagramPayload::sentAt($messaging),
            ]);
        }

        if ($account->echo_user_id === null) {
            $message->update([
                'status' => MessageStatus::Failed,
                'error' => 'No Bitrix24 employee is chosen to show Instagram-app replies as.',
            ]);

            return;
        }

        $this->syncProfile->handle($message->conversation);
        $this->push->handle($message);
    }

    /**
     * The reply sent from Bitrix24 that an echo with an id nobody has stored reports.
     *
     * Instagram reports a sent message under another form of the id than the Send API
     * returned, so the ids are compared by the name packed into them. Should that stop
     * working, a reply with the text of the echo that was sent a moment ago is taken for
     * the echoed one. A reply answers for one echo only: the same text written in the
     * Instagram app afterwards is a message of its own and is shown in Bitrix24.
     */
    private function findEchoedReply(Conversation $conversation, string $mid, string $text): ?Message
    {
        $replies = $conversation->messages()
            ->where('source', MessageSource::Bitrix)
            ->whereNull('echo_mid')
            ->where('created_at', '>=', now()->subHours(self::ECHO_WAIT_HOURS))
            ->latest()
            ->get();

        $textHash = Message::hashText($text);
        $sentAfter = now()->subSeconds(self::SAME_TEXT_SECONDS);

        return $replies->first(fn (Message $reply): bool => $reply->mid !== null && InstagramMessageId::same($reply->mid, $mid))
            ?? $replies->first(fn (Message $reply): bool => $reply->status === MessageStatus::Delivered
                && $reply->text_hash === $textHash
                && $reply->sent_at?->greaterThanOrEqualTo($sentAfter) === true);
    }
}
