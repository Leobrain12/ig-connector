<?php

namespace App\Support;

use App\Enums\MessageSource;
use App\Models\Message;

/**
 * One chat message of an open line, the way `imconnector.send.messages` takes it and answers about it.
 */
class ConnectorMessage
{
    /**
     * What Bitrix24 is handed for a stored Instagram message, or for a part of it.
     *
     * A customer message appears as written by the customer. A message the business wrote
     * outside of Bitrix24 appears as written by the employee chosen in the settings.
     * Bitrix24 does not download from the addresses of Meta, so every file is a link to
     * this connector.
     *
     * @param  string  $id  Id Bitrix24 knows this chat message under.
     * @param  array<int, array{url: string, name: string}>  $files  Files to hand over, each under its position among the attachments of the message.
     * @return array{user: array<string, mixed>, message: array<string, mixed>, chat: array<string, mixed>}
     */
    public static function for(Message $message, string $id, ?string $text, array $files): array
    {
        $conversation = $message->conversation;
        $links = [];

        foreach ($files as $position => $file) {
            $links[] = ['url' => AttachmentLink::for($message, $position, $file['name']), 'name' => $file['name']];
        }

        return [
            'user' => array_filter([
                'id' => $conversation->igsid,
                'name' => BitrixText::contactName($conversation->name, $conversation->username),
                'picture' => filled($conversation->avatar_url) ? ['url' => $conversation->avatar_url] : null,
                'url' => $conversation->profileUrl(),
            ]),
            'message' => array_filter([
                'id' => $id,
                'date' => ($message->sent_at ?? $message->created_at)->timestamp,
                'text' => $text,
                'files' => $links,
                'user_id' => $message->source === MessageSource::InstagramApp ? $conversation->account->echo_user_id : null,
            ]),
            'chat' => array_filter([
                'id' => $conversation->id,
                'name' => $conversation->username ? '@'.$conversation->username : null,
                'url' => $conversation->profileUrl(),
            ]),
        ];
    }

    /**
     * Whether Bitrix24 answers that it took fewer files than it was handed.
     *
     * Bitrix24 accepts a message also when it could not download a file of it, and lists
     * in the answer only the files it did download. An answer that lists no files at all
     * says nothing, and is not taken for a loss.
     *
     * @param  array<string, mixed>  $result  Answer of Bitrix24 about one chat message.
     */
    public static function lacksFiles(array $result, int $handedOver): bool
    {
        $taken = data_get($result, 'message.files');

        return is_array($taken) && count($taken) < $handedOver;
    }
}
