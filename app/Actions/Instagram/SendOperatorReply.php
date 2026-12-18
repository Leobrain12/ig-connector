<?php

namespace App\Actions\Instagram;

use App\Actions\Bitrix\NotifyOperator;
use App\Clients\BitrixClient;
use App\Clients\InstagramClient;
use App\Enums\MessageDirection;
use App\Enums\MessageSource;
use App\Enums\MessageStatus;
use App\Enums\MessagingWindow;
use App\Exceptions\BitrixApiException;
use App\Exceptions\InstagramApiException;
use App\Models\Conversation;
use App\Models\InstagramAccount;
use App\Models\Message;
use App\Models\Portal;
use App\Support\BitrixText;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Sends a reply an operator wrote in the Bitrix24 open-line chat to Instagram.
 *
 * Instagram accepts a reply only inside the messaging window. When the window is closed
 * no request is made at all, and the operator is told why — instead of the silent
 * "not delivered" of the standard connector.
 */
class SendOperatorReply
{
    /**
     * How long after it was handed to Bitrix24 a reply written in the Instagram app is
     * remembered as "just shown in Bitrix24".
     */
    private const int ECHO_MEMORY_SECONDS = 120;

    public function __construct(
        private readonly InstagramClient $instagram,
        private readonly NotifyOperator $notify,
    ) {}

    /**
     * @param  array<string, mixed>  $item  One item of `data.MESSAGES` of the ONIMCONNECTORMESSAGEADD event.
     * @param  string|null  $operatorAccessToken  Token of the operator who wrote the message, for notices.
     *
     * @throws InstagramApiException When Instagram is temporarily unavailable, so that the event is retried.
     * @throws ConnectionException
     */
    public function handle(Portal $portal, int $lineId, array $item, ?string $operatorAccessToken = null): void
    {
        $chatId = is_numeric(data_get($item, 'im.chat_id')) ? (int) data_get($item, 'im.chat_id') : null;
        $account = $portal->instagramAccounts()->active()->where('line_id', $lineId)->first();

        if ($account === null) {
            $this->notify->handle(
                $portal,
                $chatId,
                'Сообщение не отправлено: к этой открытой линии не подключён аккаунт Instagram. Подключите его в настройках коннектора.',
                $operatorAccessToken,
            );

            return;
        }

        $conversation = $this->findConversation($account, $item, $chatId);

        if ($conversation === null) {
            $this->notify->handle(
                $portal,
                $chatId,
                'Сообщение не отправлено: коннектор не знает этот диалог. Он появится, когда клиент напишет в Instagram.',
                $operatorAccessToken,
            );

            return;
        }

        Cache::lock(Conversation::lockName($account->id, $conversation->igsid), 120)->block(
            30,
            fn () => $this->deliver($portal, $account, $conversation, $item, $chatId, $operatorAccessToken),
        );
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function deliver(
        Portal $portal,
        InstagramAccount $account,
        Conversation $conversation,
        array $item,
        ?int $chatId,
        ?string $operatorAccessToken,
    ): void {
        $bitrixMessageId = is_numeric(data_get($item, 'im.message_id')) ? (int) data_get($item, 'im.message_id') : null;

        if ($chatId !== null && $conversation->bitrix_chat_id !== $chatId) {
            $conversation->update(['bitrix_chat_id' => $chatId]);
        }

        $message = $bitrixMessageId === null
            ? null
            : $conversation->messages()->where('bitrix_message_id', $bitrixMessageId)->first();

        if ($message !== null && $message->status !== MessageStatus::Pending) {
            return;
        }

        $text = BitrixText::toPlain(data_get($item, 'message.text'));
        $authorId = is_numeric(data_get($item, 'message.user_id')) ? (int) data_get($item, 'message.user_id') : null;

        if ($message === null && $this->isEchoComingBack($account, $conversation, $text, $authorId, $bitrixMessageId)) {
            return;
        }

        if ($text === '') {
            $this->notify->handle(
                $portal,
                $chatId,
                'Сообщение не отправлено: вложения из Битрикс24 в Instagram пока не передаются. Отправьте текст или ссылку.',
                $operatorAccessToken,
            );

            return;
        }

        $window = $conversation->messagingWindow();

        $message ??= $conversation->messages()->create([
            'direction' => MessageDirection::Outbound,
            'source' => MessageSource::Bitrix,
            'bitrix_message_id' => $bitrixMessageId,
            'text' => $text,
            'text_hash' => Message::hashText($text),
            'status' => MessageStatus::Pending,
        ]);

        if ($window === MessagingWindow::Closed) {
            $message->update(['status' => MessageStatus::Failed, 'error' => 'Messaging window is closed.']);
            $this->notify->handle($portal, $chatId, $this->windowClosedNotice($conversation), $operatorAccessToken);

            return;
        }

        $messageIds = [];

        try {
            foreach (BitrixText::chunk($text, (int) config('connector.instagram.max_text_bytes')) as $part) {
                $messageIds[] = $this->instagram->sendText(
                    $account,
                    $conversation->igsid,
                    $part,
                    asHumanAgent: $window === MessagingWindow::HumanAgent,
                );
            }
        } catch (InstagramApiException $exception) {
            if ($exception->isTransient() && $messageIds === []) {
                throw $exception;
            }

            $message->update([
                'mid' => $messageIds[0] ?? null,
                'status' => MessageStatus::Failed,
                'error' => mb_substr($exception->description, 0, 1000),
            ]);
            $this->notify->handle($portal, $chatId, $this->failureNotice($conversation, $exception), $operatorAccessToken);

            return;
        }

        $message->update(['mid' => $messageIds[0], 'status' => MessageStatus::Delivered, 'sent_at' => now()]);

        foreach (array_slice($messageIds, 1) as $messageId) {
            $conversation->messages()->create([
                'mid' => $messageId,
                'direction' => MessageDirection::Outbound,
                'source' => MessageSource::Bitrix,
                'status' => MessageStatus::Delivered,
                'sent_at' => now(),
            ]);
        }

        $this->confirmDelivery($portal, $account, $conversation, $chatId, $bitrixMessageId, $messageIds);
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function findConversation(InstagramAccount $account, array $item, ?int $chatId): ?Conversation
    {
        $externalChatId = data_get($item, 'chat.id');

        if (is_string($externalChatId) && $externalChatId !== '') {
            $conversation = $account->conversations()->whereKey($externalChatId)->first();

            if ($conversation !== null) {
                return $conversation;
            }
        }

        return $chatId === null ? null : $account->conversations()->where('bitrix_chat_id', $chatId)->first();
    }

    /**
     * Whether the event is Bitrix24 reporting a message this connector has just put into
     * the chat on behalf of an employee (a reply written in the Instagram app).
     * Sending it would deliver the same text to the customer twice.
     *
     * Bitrix24 reports every copy it holds. Normally there is one, so one report is expected
     * and a later message with the same text is a reply of an operator. A reply that had to
     * be handed over more than once may be in the chat several times: every report with its
     * text is then one of the copies. The memory runs from the last hand-over, because a
     * retry can come long after the reply was written.
     *
     * A reply that is only a photo is reported with no text, which is the text it has.
     * When Bitrix24 could not download a file of the reply, the chat shows a notice of
     * Bitrix24 instead, and the report carries that notice. Its wording is not known here,
     * so the first message of the employee the replies are shown as is then taken for
     * the report, whatever its text.
     *
     * @param  int|null  $authorId  Employee Bitrix24 names as the author of the message.
     */
    private function isEchoComingBack(
        InstagramAccount $account,
        Conversation $conversation,
        string $text,
        ?int $authorId,
        ?int $bitrixMessageId,
    ): bool {
        $mayBeFileNotice = $authorId !== null && $authorId === $account->echo_user_id;

        $echo = $conversation->messages()
            ->where('source', MessageSource::InstagramApp)
            ->where(fn (Builder $query) => $query
                ->where('text_hash', Message::hashText($text))
                ->when($mayBeFileNotice, fn (Builder $query) => $query->orWhere('bitrix_lacks_files', true)))
            ->where('bitrix_pushed_at', '>=', now()->subSeconds(self::ECHO_MEMORY_SECONDS))
            ->where(fn (Builder $query) => $query
                ->whereNull('bitrix_message_id')
                ->orWhere('bitrix_push_attempts', '>', 1))
            ->latest()
            ->first();

        if ($echo === null) {
            return false;
        }

        $echo->update(['bitrix_message_id' => $bitrixMessageId]);

        return true;
    }

    /**
     * @param  list<string>  $messageIds
     */
    private function confirmDelivery(
        Portal $portal,
        InstagramAccount $account,
        Conversation $conversation,
        ?int $chatId,
        ?int $bitrixMessageId,
        array $messageIds,
    ): void {
        if ($chatId === null || $bitrixMessageId === null) {
            return;
        }

        try {
            BitrixClient::for($portal)->confirmDelivery(
                (int) $account->line_id,
                $chatId,
                $bitrixMessageId,
                $conversation->id,
                $messageIds,
            );
        } catch (BitrixApiException|ConnectionException $exception) {
            Log::info('Delivery status was not sent to Bitrix24.', [
                'conversation' => $conversation->id,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    private function windowClosedNotice(Conversation $conversation): string
    {
        if ($conversation->last_customer_activity_at === null) {
            return 'Сообщение не отправлено в Instagram: клиент ещё ни разу не написал в этот диалог. '
                .'Instagram разрешает писать только после сообщения клиента.';
        }

        $limit = config('connector.instagram.human_agent.enabled')
            ? 'в течение '.config('connector.instagram.human_agent.window_days').' дней'
            : 'в течение '.config('connector.instagram.standard_window_hours').' часов';

        return 'Сообщение не отправлено в Instagram: окно переписки закрыто. '
            .'Последнее сообщение клиента — '.$conversation->last_customer_activity_at->format('d.m.Y H:i').' (UTC), '
            ."а отвечать Instagram разрешает только {$limit} после него. "
            .'Диалог снова откроется, когда клиент напишет сам.';
    }

    private function failureNotice(Conversation $conversation, InstagramApiException $exception): string
    {
        if ($exception->isOutsideWindow()) {
            return $this->windowClosedNotice($conversation);
        }

        if ($exception->isTokenInvalid()) {
            return 'Сообщение не отправлено в Instagram: доступ к аккаунту истёк или отозван. '
                .'Переподключите Instagram в настройках коннектора.';
        }

        $codes = implode('/', array_filter([$exception->errorCode, $exception->errorSubcode]));

        return 'Сообщение не отправлено в Instagram. Ответ Instagram: '.$exception->description
            .($codes === '' ? '' : " (код {$codes})").'.';
    }
}
