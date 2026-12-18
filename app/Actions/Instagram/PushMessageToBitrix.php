<?php

namespace App\Actions\Instagram;

use App\Clients\BitrixClient;
use App\Enums\MessageSource;
use App\Enums\MessageStatus;
use App\Exceptions\BitrixApiException;
use App\Jobs\PushFilesToBitrixAgainJob;
use App\Models\Message;
use App\Support\ConnectorMessage;
use App\Support\InstagramPayload;

/**
 * Puts a stored Instagram message into the open-line chat of the portal.
 *
 * Bitrix24 can accept a message and still lose the connection before it answers, and it
 * does not recognise the same message when it is handed over again. Every attempt is
 * therefore counted before the call: a message handed over more than once may be in
 * the chat more than once.
 *
 * Bitrix24 also accepts a message whose file it could not download in time; the chat then
 * says that a file was not received. When the answer lists fewer files than were handed
 * over, the message remembers that, and the files are handed over again later, apart from
 * the text. The answer does not tell which of several files is missing, so all files of
 * the message go again.
 *
 * Files of a message shown as written by an employee are not handed over again. Bitrix24
 * reports every such chat message back as a message of that employee, and one more of
 * them is one more report that must not be taken for a reply to the customer.
 */
class PushMessageToBitrix
{
    /**
     * @throws BitrixApiException
     */
    public function handle(Message $message): void
    {
        $conversation = $message->conversation;
        $account = $conversation->account;
        $files = InstagramPayload::files($message->attachments ?? []);

        $payload = ConnectorMessage::for(
            $message,
            (string) ($message->mid ?? $message->id),
            filled($message->text) || $files !== [] ? $message->text : '[Сообщение без текста]',
            $files,
        );

        $message->increment('bitrix_push_attempts', 1, ['bitrix_pushed_at' => now()]);

        $result = BitrixClient::for($account->portal)->sendMessages((int) $account->line_id, [$payload])[0] ?? [];

        if (($result['SUCCESS'] ?? true) === false) {
            throw new BitrixApiException(
                'imconnector.send.messages',
                'MESSAGE_REJECTED',
                (string) json_encode($result['ERRORS'] ?? [], JSON_UNESCAPED_UNICODE),
                200,
            );
        }

        if (is_numeric(data_get($result, 'session.CHAT_ID'))) {
            $conversation->update(['bitrix_chat_id' => (int) data_get($result, 'session.CHAT_ID')]);
        }

        $lacksFiles = ConnectorMessage::lacksFiles($result, count($files));

        $message->update(['status' => MessageStatus::Delivered, 'error' => null, 'bitrix_lacks_files' => $lacksFiles]);

        if ($lacksFiles && $message->source !== MessageSource::InstagramApp) {
            PushFilesToBitrixAgainJob::plan($message, array_keys($files), 1);
        }
    }
}
