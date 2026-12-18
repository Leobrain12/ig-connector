<?php

namespace App\Actions\Bitrix;

use App\Exceptions\BitrixApiException;
use App\Jobs\RegisterConnectorJob;
use App\Models\Portal;

/**
 * Stores a portal that installed (or reinstalled) the application.
 *
 * Nothing the installer's request claims is trusted: the refresh token it brings is
 * exchanged at the Bitrix24 OAuth server and the portal is taken from that answer.
 */
class InstallPortal
{
    public function __construct(private readonly RequestBitrixTokens $requestTokens) {}

    /**
     * @throws BitrixApiException
     */
    public function handle(string $refreshToken, ?string $claimedMemberId = null, ?string $applicationToken = null): Portal
    {
        $tokens = $this->requestTokens->handle($refreshToken);

        if (filled($claimedMemberId) && ! hash_equals($tokens['member_id'], (string) $claimedMemberId)) {
            throw new BitrixApiException('oauth.token', 'MEMBER_MISMATCH', 'The token belongs to another portal.', 403);
        }

        $portal = Portal::firstOrNew(['member_id' => $tokens['member_id']]);
        $portal->domain = $tokens['domain'];
        $portal->is_active = true;
        $portal->credentials = array_filter([
            ...($portal->credentials ?? []),
            'access_token' => $tokens['access_token'],
            'refresh_token' => $tokens['refresh_token'],
            'expires_at' => $tokens['expires_at'],
            'application_token' => $applicationToken ?: $portal->applicationToken(),
        ]);
        $portal->save();

        RegisterConnectorJob::dispatch($portal->id);

        return $portal;
    }
}
