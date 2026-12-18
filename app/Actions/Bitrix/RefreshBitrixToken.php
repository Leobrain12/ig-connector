<?php

namespace App\Actions\Bitrix;

use App\Exceptions\BitrixApiException;
use App\Models\Portal;
use Illuminate\Support\Facades\Cache;

/**
 * Refreshes the access token of a portal.
 *
 * A refresh token works once, so concurrent workers must not refresh in parallel:
 * the work is done under a lock and a worker that waited reuses the fresh token.
 */
class RefreshBitrixToken
{
    public function __construct(private readonly RequestBitrixTokens $requestTokens) {}

    /**
     * @throws BitrixApiException
     */
    public function handle(Portal $portal): Portal
    {
        return Cache::lock("bitrix-token-refresh:{$portal->id}", 20)->block(10, function () use ($portal): Portal {
            $current = $portal->fresh() ?? $portal;

            if ($current->accessToken() !== $portal->accessToken() && ! $current->accessTokenExpired()) {
                return $current;
            }

            $tokens = $this->requestTokens->handle((string) $current->refreshToken());

            $current->domain = $tokens['domain'];
            $current->storeTokens($tokens);

            return $current;
        });
    }
}
