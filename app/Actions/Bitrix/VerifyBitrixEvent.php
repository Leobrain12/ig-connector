<?php

namespace App\Actions\Bitrix;

use App\Clients\BitrixClient;
use App\Exceptions\BitrixApiException;
use App\Models\Portal;
use Illuminate\Http\Client\ConnectionException;

/**
 * Decides whether an incoming event really comes from a portal that installed the application.
 *
 * Every event carries the application token of the portal. Once the token is known it is
 * the only thing checked. Bitrix24 does not hand the token over during an interface
 * installation, so the first event of a portal is confirmed differently: the access token
 * it carries must work on the stored address of the portal and belong to this application.
 */
class VerifyBitrixEvent
{
    /**
     * @param  array<string, mixed>  $payload
     * @return Portal|null The portal the event belongs to, or null when the event must be rejected.
     */
    public function handle(array $payload): ?Portal
    {
        $memberId = data_get($payload, 'auth.member_id');
        $applicationToken = data_get($payload, 'auth.application_token');

        if (! is_string($memberId) || ! is_string($applicationToken) || $applicationToken === '') {
            return null;
        }

        $portal = Portal::query()->where('member_id', $memberId)->first();

        if ($portal === null) {
            return null;
        }

        $knownToken = $portal->applicationToken() ?: config('connector.bitrix.application_token');

        if (filled($knownToken)) {
            return hash_equals((string) $knownToken, $applicationToken) ? $portal : null;
        }

        if (! $this->accessTokenBelongsToApplication($portal, data_get($payload, 'auth.access_token'))) {
            return null;
        }

        $portal->storeApplicationToken($applicationToken);

        return $portal;
    }

    private function accessTokenBelongsToApplication(Portal $portal, mixed $accessToken): bool
    {
        if (! is_string($accessToken) || $accessToken === '') {
            return false;
        }

        try {
            $application = BitrixClient::for($portal)->appInfo($accessToken);
        } catch (BitrixApiException|ConnectionException) {
            return false;
        }

        $expectedCode = config('connector.bitrix.app_code');

        return blank($expectedCode) || ($application['CODE'] ?? null) === $expectedCode;
    }
}
