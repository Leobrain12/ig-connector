<?php

namespace App\Actions\Instagram;

use App\Clients\BitrixClient;
use App\Exceptions\BitrixApiException;
use App\Models\Message;
use App\Support\ConnectorMessage;
use App\Support\InstagramPayload;

/**
 * Hands files of a message to Bitrix24 once more, after Bitrix24 took the message without them.
 *
 * The text of the message is already in the chat, so only the files go. Every file goes
 * as a chat message of its own: the answer then tells which file is still missing.
 */
class PushFilesToBitrixAgain
{
    /**
     * @param  list<int>  $positions  Positions of the files among the attachments of the message.
     * @param  int  $attempt  Number of this repeated hand-over; it keeps the ids of the chat messages apart.
     * @return list<int> Positions of the files Bitrix24 did not take this time either.
     *
     * @throws BitrixApiException
     */
    public function handle(Message $message, array $positions, int $attempt): array
    {
        $account = $message->conversation->account;
        $files = array_intersect_key(InstagramPayload::files($message->attachments ?? []), array_flip($positions));

        if ($files === []) {
            return [];
        }

        $chatMessages = [];

        foreach ($files as $position => $file) {
            $chatMessages[] = ConnectorMessage::for(
                $message,
                sprintf('%s:file%d:%d', $message->mid ?? $message->id, $position, $attempt),
                null,
                [$position => $file],
            );
        }

        $message->increment('bitrix_push_attempts', 1, ['bitrix_pushed_at' => now()]);

        $results = BitrixClient::for($account->portal)->sendMessages((int) $account->line_id, $chatMessages);
        $missing = [];

        foreach (array_keys($files) as $number => $position) {
            $result = $results[$number] ?? [];

            if (($result['SUCCESS'] ?? true) === false || ConnectorMessage::lacksFiles($result, 1)) {
                $missing[] = $position;
            }
        }

        $message->update(['bitrix_lacks_files' => $missing !== []]);

        return $missing;
    }
}
