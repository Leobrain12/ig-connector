<?php

namespace App\Actions\Instagram;

use App\Clients\InstagramClient;
use App\Exceptions\InstagramApiException;
use App\Models\Message;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;

/**
 * Opens a file of an Instagram message at Meta so that it can be passed on without being stored.
 *
 * Meta signs the address of a file for a limited time. When the address that came with the
 * message no longer works, a fresh one is asked from Meta and remembered for the next request.
 */
class FetchAttachment
{
    public function __construct(
        private readonly InstagramClient $instagram,
    ) {}

    /**
     * @param  int  $index  Position of the file among the attachments of the message.
     * @return Response|null Answer of Meta with the file still unread; null when Meta does not give the file.
     */
    public function handle(Message $message, int $index): ?Response
    {
        return $this->open($message->attachments[$index]['url'] ?? null)
            ?? $this->open($this->freshUrl($message, $index));
    }

    private function open(?string $url): ?Response
    {
        if (blank($url)) {
            return null;
        }

        try {
            $response = $this->instagram->openFile($url);
        } catch (ConnectionException) {
            return null;
        }

        return $response->successful() ? $response : null;
    }

    private function freshUrl(Message $message, int $index): ?string
    {
        if ($message->mid === null) {
            return null;
        }

        try {
            $url = $this->instagram->attachmentUrls($message->conversation->account, $message->mid)[$index] ?? null;
        } catch (InstagramApiException|ConnectionException $exception) {
            Log::info('A fresh address of an Instagram file was not received.', [
                'message' => $message->id,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }

        if (blank($url)) {
            return null;
        }

        $attachments = $message->attachments;
        $attachments[$index]['url'] = $url;
        $message->update(['attachments' => $attachments]);

        return $url;
    }
}
