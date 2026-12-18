<?php

namespace App\Actions\Bitrix;

use App\Clients\BitrixClient;
use App\Exceptions\BitrixApiException;
use App\Models\Portal;
use Illuminate\Http\Client\ConnectionException;

/**
 * Confirms that a settings page was opened by a real user of an installed portal.
 *
 * Bitrix24 opens the page with the member id of the portal and an access token of the
 * current user. The token is checked against the stored address of the portal (never
 * the one from the request) and must be issued for this application.
 */
class AuthenticatePlacement
{
    /**
     * @return array{portal: Portal, user_id: int}|null Null when the request must be rejected.
     */
    public function handle(?string $memberId, ?string $accessToken): ?array
    {
        if (blank($memberId) || blank($accessToken)) {
            return null;
        }

        $portal = Portal::query()->where('member_id', $memberId)->where('is_active', true)->first();

        if ($portal === null) {
            return null;
        }

        $client = BitrixClient::for($portal);

        try {
            $application = $client->appInfo((string) $accessToken);
            $profile = $client->profile((string) $accessToken);
        } catch (BitrixApiException|ConnectionException) {
            return null;
        }

        $expectedCode = config('connector.bitrix.app_code');

        if (filled($expectedCode) && ($application['CODE'] ?? null) !== $expectedCode) {
            return null;
        }

        if (! is_numeric($profile['ID'] ?? null)) {
            return null;
        }

        return ['portal' => $portal, 'user_id' => (int) $profile['ID']];
    }
}
