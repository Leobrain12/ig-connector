<?php

namespace App\Support;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

/**
 * Short-lived encrypted token that carries the settings context (portal, line, user)
 * between the Bitrix24 slider, the Meta login round trip and the settings forms.
 *
 * The settings page lives in a third-party iframe where cookies are unreliable, so the
 * context travels in the token instead of a session.
 */
class SignedState
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public static function issue(array $payload, int $ttlSeconds = 7200): string
    {
        $encrypted = Crypt::encryptString((string) json_encode([
            ...$payload,
            'exp' => now()->timestamp + $ttlSeconds,
        ]));

        return rtrim(strtr($encrypted, '+/', '-_'), '=');
    }

    /**
     * @return array<string, mixed>|null Null when the token is forged, malformed or expired.
     */
    public static function read(?string $token): ?array
    {
        if ($token === null || $token === '') {
            return null;
        }

        try {
            $payload = json_decode(Crypt::decryptString(strtr($token, '-_', '+/')), true);
        } catch (DecryptException) {
            return null;
        }

        if (! is_array($payload) || (int) ($payload['exp'] ?? 0) < now()->timestamp) {
            return null;
        }

        unset($payload['exp']);

        return $payload;
    }
}
