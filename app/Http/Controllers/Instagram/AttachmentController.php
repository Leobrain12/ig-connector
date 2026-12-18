<?php

namespace App\Http\Controllers\Instagram;

use App\Actions\Instagram\FetchAttachment;
use App\Http\Controllers\Controller;
use App\Models\Message;
use App\Support\InstagramPayload;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Passes a file of an Instagram message on to the holder of its signed link.
 *
 * Bitrix24 does not download from the addresses of Meta, so it downloads from here.
 * Nothing is stored: the file is read from Meta while it is being sent.
 */
class AttachmentController extends Controller
{
    /**
     * Size of the parts a file is passed on in.
     */
    private const int PART_BYTES = 65536;

    /**
     * @param  int  $index  Position of the file among the attachments of the message.
     */
    public function show(Message $message, int $index, FetchAttachment $fetch): StreamedResponse
    {
        $file = InstagramPayload::files($message->attachments ?? [])[$index] ?? null;

        abort_if($file === null, 404);

        $source = $fetch->handle($message, $index);

        abort_if($source === null, 502, 'Instagram does not give the file.');

        $limit = (int) config('connector.instagram.attachments.max_megabytes') * 1024 * 1024;
        $length = $source->header('Content-Length');

        abort_if(is_numeric($length) && (int) $length > $limit, 502, 'The file is larger than the connector passes on.');

        $body = $source->toPsrResponse()->getBody();

        return response()->streamDownload(function () use ($body, $limit): void {
            $left = $limit;

            while ($left > 0 && ! $body->eof()) {
                $part = $body->read(min(self::PART_BYTES, $left));
                $left -= strlen($part);

                echo $part;
                flush();
            }
        }, $file['name'], array_filter([
            'Content-Type' => $source->header('Content-Type') ?: 'application/octet-stream',
            'Content-Length' => is_numeric($length) ? $length : null,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]));
    }
}
