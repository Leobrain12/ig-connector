<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/**
 * Reads the parts of an Instagram messaging webhook item the connector works with.
 */
class InstagramPayload
{
    /**
     * Attachment types that carry a downloadable file.
     *
     * @var array<string, string>
     */
    private const array FILE_NAMES = [
        'image' => 'image.jpg',
        'video' => 'video.mp4',
        'audio' => 'audio.mp4',
        'file' => 'file',
    ];

    /**
     * @param  array<string, mixed>  $messaging
     * @return list<array{type: string, url: string|null}>
     */
    public static function attachments(array $messaging): array
    {
        $attachments = [];

        foreach ((array) data_get($messaging, 'message.attachments', []) as $attachment) {
            $attachments[] = [
                'type' => (string) data_get($attachment, 'type', 'file'),
                'url' => data_get($attachment, 'payload.url'),
            ];
        }

        return $attachments;
    }

    /**
     * Text of the message as the operator should see it, including what cannot be shown as a file.
     *
     * @param  array<string, mixed>  $messaging
     */
    public static function text(array $messaging): string
    {
        $lines = [];

        if (filled(data_get($messaging, 'message.text'))) {
            $lines[] = (string) data_get($messaging, 'message.text');
        }

        if (data_get($messaging, 'message.is_unsupported')) {
            $lines[] = '[Сообщение такого типа Instagram не передаёт — откройте диалог в приложении Instagram]';
        }

        if (filled(data_get($messaging, 'message.reply_to.story.url'))) {
            $lines[] = '[Ответ на историю] '.data_get($messaging, 'message.reply_to.story.url');
        }

        foreach (self::attachments($messaging) as $attachment) {
            if (! isset(self::FILE_NAMES[$attachment['type']])) {
                $lines[] = trim("[Вложение: {$attachment['type']}] ".$attachment['url']);
            }
        }

        return implode("\n", $lines);
    }

    /**
     * Attachments that are files, each under its position in the message, with the address
     * Meta gave for it and the name Bitrix24 shows it under.
     *
     * @param  list<array{type: string, url: string|null}>  $attachments
     * @return array<int, array{url: string, name: string}>
     */
    public static function files(array $attachments): array
    {
        $files = [];

        foreach ($attachments as $index => $attachment) {
            if (isset(self::FILE_NAMES[$attachment['type']]) && filled($attachment['url'])) {
                $files[$index] = ['url' => (string) $attachment['url'], 'name' => self::FILE_NAMES[$attachment['type']]];
            }
        }

        return $files;
    }

    /**
     * Moment the message was sent (the webhook timestamp is in milliseconds).
     *
     * @param  array<string, mixed>  $messaging
     */
    public static function sentAt(array $messaging): Carbon
    {
        $timestamp = data_get($messaging, 'timestamp');

        return is_numeric($timestamp) ? Carbon::createFromTimestampMs((int) $timestamp) : now();
    }
}
