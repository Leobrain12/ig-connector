<?php

use App\Clients\BitrixClient;
use App\Exceptions\BitrixApiException;
use App\Models\Portal;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * Answer of the Bitrix24 OAuth server with a fresh token pair for the given portal address.
 *
 * @return array<string, mixed>
 */
function refreshedBitrixTokens(Portal $portal, string $domain): array
{
    return [
        'access_token' => 'fresh-access-token',
        'refresh_token' => 'fresh-refresh-token',
        'expires_in' => 3600,
        'member_id' => $portal->member_id,
        'client_endpoint' => "https://{$domain}/rest/",
    ];
}

it('refreshes a token the portal rejects and repeats the call', function () {
    $portal = Portal::factory()->create();
    Http::fake([
        bitrixRestUrl($portal, 'profile') => Http::sequence()
            ->push(['error' => 'expired_token', 'error_description' => 'The access token provided has expired.'], 401)
            ->push(['result' => ['ID' => '7']]),
        'oauth.bitrix.info/oauth/token/*' => Http::response(refreshedBitrixTokens($portal, $portal->domain)),
    ]);

    $response = BitrixClient::for($portal)->call('profile');

    expect($response)->toBe(['result' => ['ID' => '7']]);
    expect($portal->refresh())
        ->accessToken()->toBe('fresh-access-token')
        ->refreshToken()->toBe('fresh-refresh-token')
        ->applicationToken()->toBe('bitrix-application-token');
    Http::assertSent(fn (Request $request) => $request->url() === bitrixRestUrl($portal, 'profile')
        && $request['auth'] === 'fresh-access-token');
    Http::assertSent(fn (Request $request) => str_contains($request->url(), 'oauth.bitrix.info')
        && $request['refresh_token'] === 'bitrix-refresh-token');
});

it('refreshes a token past its lifetime before calling and follows the portal to its new address', function () {
    $portal = Portal::factory()->withExpiredAccessToken()->create(['domain' => 'old-name.bitrix24.ru']);
    Http::fake([
        'oauth.bitrix.info/oauth/token/*' => Http::response(refreshedBitrixTokens($portal, 'new-name.bitrix24.ru')),
        'https://new-name.bitrix24.ru/rest/profile.json' => Http::response(['result' => ['ID' => '7']]),
    ]);

    BitrixClient::for($portal)->call('profile');

    expect($portal->refresh()->domain)->toBe('new-name.bitrix24.ru');
    Http::assertSentCount(2);
    Http::assertSent(fn (Request $request) => $request->url() === 'https://new-name.bitrix24.ru/rest/profile.json'
        && $request['auth'] === 'fresh-access-token');
});

it('does not refresh the portal token when a user token is rejected', function () {
    $portal = Portal::factory()->create();
    Http::fake([
        bitrixRestUrl($portal, 'profile') => Http::response(['error' => 'expired_token', 'error_description' => 'Expired.'], 401),
    ]);

    expect(fn () => BitrixClient::for($portal)->call('profile', [], 'user-access-token'))
        ->toThrow(BitrixApiException::class, 'expired_token');

    Http::assertSentCount(1);
    expect($portal->refresh()->accessToken())->toBe('bitrix-access-token');
});

it('keeps the client secret out of the error when the OAuth server is unreachable', function () {
    $portal = Portal::factory()->withExpiredAccessToken()->create();
    Http::fake([
        'oauth.bitrix.info/oauth/token/*' => fn (Request $request) => throw new ConnectionException(
            'cURL error 28: Operation timed out for '.$request->url(),
        ),
    ]);

    expect(fn () => BitrixClient::for($portal)->call('profile'))->toThrow(function (ConnectionException $exception) {
        expect($exception->getMessage())
            ->toBe('Bitrix24 OAuth server is unreachable.')
            ->not->toContain('bitrix-client-secret');
    });
});

it('throws the error code Bitrix24 answers with', function () {
    $portal = Portal::factory()->create();
    Http::fake([
        bitrixRestUrl($portal, 'imconnector.activate') => Http::response([
            'error' => 'CONNECTOR_NOT_FOUND',
            'error_description' => 'Connector is not registered',
        ], 400),
    ]);

    try {
        BitrixClient::for($portal)->activateConnector(3, true);
        $this->fail('The call was expected to throw.');
    } catch (BitrixApiException $exception) {
        expect($exception)
            ->method->toBe('imconnector.activate')
            ->errorCode->toBe('CONNECTOR_NOT_FOUND')
            ->description->toBe('Connector is not registered')
            ->status->toBe(400);
    }
});
