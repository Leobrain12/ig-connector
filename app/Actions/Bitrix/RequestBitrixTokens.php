<?php

namespace App\Actions\Bitrix;

use App\Exceptions\BitrixApiException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Exchanges a refresh token for a new token pair at the Bitrix24 OAuth server.
 *
 * The answer comes from Bitrix24 itself and is bound to this application's client
 * secret, so the portal it names (member id, address) can be trusted — unlike the
 * values a browser or a webhook sends.
 */
class RequestBitrixTokens
{
    /**
     * @return array{access_token: string, refresh_token: string, expires_at: int, member_id: string, domain: string}
     *
     * @throws BitrixApiException
     * @throws ConnectionException
     */
    public function handle(string $refreshToken): array
    {
        try {
            $response = Http::acceptJson()
                ->connectTimeout(5)
                ->timeout(20)
                ->get((string) config('connector.bitrix.oauth_url'), [
                    'grant_type' => 'refresh_token',
                    'client_id' => config('connector.bitrix.client_id'),
                    'client_secret' => config('connector.bitrix.client_secret'),
                    'refresh_token' => $refreshToken,
                ]);
        } catch (ConnectionException) {
            // The original error quotes the request address, which carries the client secret.
            throw new ConnectionException('Bitrix24 OAuth server is unreachable.');
        }

        $domain = parse_url((string) $response->json('client_endpoint'), PHP_URL_HOST);

        if (
            $response->failed()
            || $response->json('error') !== null
            || ! is_string($response->json('access_token'))
            || ! is_string($response->json('refresh_token'))
            || ! is_string($response->json('member_id'))
            || ! is_string($domain)
        ) {
            throw BitrixApiException::fromResponse('oauth.token', $response);
        }

        return [
            'access_token' => $response->json('access_token'),
            'refresh_token' => $response->json('refresh_token'),
            'expires_at' => now()->timestamp + max(0, (int) $response->json('expires_in', 3600) - 60),
            'member_id' => $response->json('member_id'),
            'domain' => $domain,
        ];
    }
}
