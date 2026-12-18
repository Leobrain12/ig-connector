<?php

namespace App\Support;

/**
 * Conversions between Bitrix24 chat markup and the plain text Instagram accepts.
 */
class BitrixText
{
    /**
     * Turn a Bitrix24 chat message (BB-codes) into plain text.
     */
    public static function toPlain(?string $text): string
    {
        $text = (string) $text;

        $text = preg_replace('/\[br\s*\/?\]/i', "\n", $text) ?? $text;
        $text = preg_replace_callback(
            '/\[url=([^\]]+)\](.*?)\[\/url\]/is',
            fn (array $match): string => trim($match[2]) === '' || trim($match[2]) === trim($match[1])
                ? trim($match[1])
                : trim($match[2]).' ('.trim($match[1]).')',
            $text,
        ) ?? $text;
        $text = preg_replace('/\[\/?(?:b|i|u|s|url|quote|code|size|color|user|chat|send|put|call|icon|disk|attach)(?:=[^\]]*)?\]/i', '', $text) ?? $text;
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;

        return trim(html_entity_decode($text, ENT_QUOTES | ENT_HTML5));
    }

    /**
     * Split text into parts that fit Instagram's byte limit without breaking a character,
     * preferring to cut at a line break or a space.
     *
     * @return list<string>
     */
    public static function chunk(string $text, int $maxBytes): array
    {
        $chunks = [];

        while (strlen($text) > $maxBytes) {
            $part = mb_strcut($text, 0, $maxBytes, 'UTF-8');
            $cutAt = max((int) mb_strrpos($part, "\n"), (int) mb_strrpos($part, ' '));

            if ($cutAt > mb_strlen($part) / 2) {
                $part = mb_substr($part, 0, $cutAt);
            }

            $chunks[] = trim($part);
            $text = ltrim(substr($text, strlen($part)));
        }

        if ($text !== '') {
            $chunks[] = $text;
        }

        return $chunks;
    }

    /**
     * Reduce an Instagram display name to what Bitrix24 accepts as a contact name:
     * letters, spaces, hyphens and apostrophes, at most 25 characters.
     */
    public static function contactName(?string $name, ?string $username): string
    {
        foreach ([$name, $username] as $candidate) {
            $clean = preg_replace("/[^\p{L}\s'\-]+/u", ' ', (string) $candidate) ?? '';
            $clean = trim(preg_replace('/\s+/u', ' ', $clean) ?? '', " -'");

            if ($clean !== '') {
                return trim(mb_substr($clean, 0, 25));
            }
        }

        return 'Instagram';
    }
}
