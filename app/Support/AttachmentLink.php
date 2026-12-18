<?php

namespace App\Support;

use App\Models\Message;
use Illuminate\Support\Facades\URL;

/**
 * Link of this connector to a file of an Instagram message.
 *
 * Bitrix24 does not download from the addresses of Meta, so it is given this link instead
 * and the connector passes the file on. The link is signed and stops working after the
 * configured number of days. Only the path is signed, so the link holds whatever proxy or
 * tunnel stands in front of the application.
 */
class AttachmentLink
{
    /**
     * @param  int  $index  Position of the file among the attachments of the message.
     * @param  string  $name  File name the address ends with: a downloader may judge a file by its address.
     */
    public static function for(Message $message, int $index, string $name): string
    {
        return URL::to(URL::temporarySignedRoute(
            'instagram.attachments.show',
            now()->addDays((int) config('connector.instagram.attachments.link_days')),
            ['message' => $message, 'index' => $index, 'name' => $name],
            absolute: false,
        ));
    }
}
