<?php

use App\Exceptions\BitrixApiException;
use App\Jobs\RegisterConnectorJob;
use App\Models\Portal;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

it('registers the connector with the settings page and subscribes to the portal events', function () {
    $this->freezeSecond();
    $portal = Portal::factory()->create();
    Http::fake([
        bitrixRestUrl($portal, 'imconnector.register') => Http::response(['result' => ['result' => true]]),
        bitrixRestUrl($portal, 'event.bind') => Http::response(['result' => true]),
    ]);

    RegisterConnectorJob::dispatchSync($portal->id);

    Http::assertSent(fn (Request $request) => $request->url() === bitrixRestUrl($portal, 'imconnector.register')
        && $request['ID'] === 'igc_direct'
        && $request['PLACEMENT_HANDLER'] === 'https://connector.test/bitrix/settings'
        && $request['NEED_SIGNATURE'] === false
        && str_starts_with($request['ICON']['DATA_IMAGE'], 'data:image/svg+xml')
        && $request['auth'] === 'bitrix-access-token');

    foreach (['ONIMCONNECTORMESSAGEADD', 'ONIMCONNECTORSTATUSDELETE', 'ONIMCONNECTORLINEDELETE', 'ONAPPUNINSTALL'] as $event) {
        Http::assertSent(fn (Request $request) => $request->url() === bitrixRestUrl($portal, 'event.bind')
            && $request['event'] === $event
            && $request['handler'] === 'https://connector.test/bitrix/events');
    }

    expect($portal->refresh()->connector_registered_at->equalTo(now()))->toBeTrue();
});

it('treats an event handler that is already bound as registered', function () {
    $portal = Portal::factory()->create();
    Http::fake([
        bitrixRestUrl($portal, 'imconnector.register') => Http::response(['result' => ['result' => true]]),
        bitrixRestUrl($portal, 'event.bind') => Http::response([
            'error' => 'ERROR_CORE',
            'error_description' => 'Handler already binded',
        ], 400),
    ]);

    RegisterConnectorJob::dispatchSync($portal->id);

    expect($portal->refresh()->connector_registered_at)->not->toBeNull();
});

it('fails when Bitrix24 refuses to register the connector', function () {
    $portal = Portal::factory()->create();
    Http::fake([
        bitrixRestUrl($portal, 'imconnector.register') => Http::response([
            'error' => 'WRONG_AUTH_TYPE',
            'error_description' => 'Current authorization type is denied for this method',
        ], 403),
    ]);

    expect(fn () => RegisterConnectorJob::dispatchSync($portal->id))
        ->toThrow(BitrixApiException::class, 'WRONG_AUTH_TYPE');

    expect($portal->refresh()->connector_registered_at)->toBeNull();
});

it('does not call a portal that removed the application', function () {
    $portal = Portal::factory()->inactive()->create();
    Http::fake();

    RegisterConnectorJob::dispatchSync($portal->id);

    Http::assertNothingSent();
});
