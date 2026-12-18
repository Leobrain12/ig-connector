<?php

namespace App\Support;

/**
 * Works with Instagram message ids, which Meta writes differently for one and the same message.
 *
 * The Send API and the Graph API name a message `new_ig_dm_item:…`, while a webhook names
 * the same message `ig_dm_item:…` with the same numbers. Both come packed in Meta's own
 * variant of base64, so the two strings look unrelated until they are unpacked.
 */
class InstagramMessageId
{
    /**
     * What Meta writes in a packed id instead of the characters it does not keep there.
     *
     * @var array<string, string>
     */
    private const array ESCAPES = ['ZA' => 'Z', 'ZB' => '+', 'ZC' => '/', 'ZD' => '='];

    /**
     * Start of the name the Send API and the Graph API give to a message.
     */
    private const string GRAPH_PREFIX = 'new_';

    /**
     * Whether both ids name one message.
     */
    public static function same(string $first, string $second): bool
    {
        if ($first === $second) {
            return true;
        }

        $name = self::name($first);

        return $name !== null && $name === self::name($second);
    }

    /**
     * The id under which the Graph API shows the message. It refuses the id a webhook gave.
     * An id that is not a packed name is returned as it is.
     */
    public static function forGraph(string $messageId): string
    {
        $name = self::name($messageId);

        return $name === null
            ? $messageId
            : strtr(base64_encode(self::GRAPH_PREFIX.$name), array_flip(self::ESCAPES));
    }

    /**
     * The name packed into an id, without the start the Graph API adds to it.
     * Null when the id is not a packed name, so it can only be used as it is.
     */
    private static function name(string $messageId): ?string
    {
        $name = base64_decode(strtr($messageId, self::ESCAPES), true);

        if ($name === false || preg_match('/^[\x21-\x7E]+$/', $name) !== 1) {
            return null;
        }

        return str_starts_with($name, self::GRAPH_PREFIX)
            ? substr($name, strlen(self::GRAPH_PREFIX))
            : $name;
    }
}
