<?php

use App\Jobs\RegisterConnectorJob;
use App\Models\Portal;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/**
 * Answer of the Bitrix24 OAuth server for the portal `clinic.bitrix24.ru`.
 *
 * @return array<string, mixed>
 */
function bitrixOAuthTokens(string $memberId = 'member-1'): array
{
    return [
        'access_token' => 'issued-access-token',
        'refresh_token' => 'issued-refresh-token',
        'expires_in' => 3600,
        'member_id' => $memberId,
        'domain' => 'oauth.bitrix.info',
        'client_endpoint' => 'https://clinic.bitrix24.ru/rest/',
    ];
}

it('stores the portal the OAuth server confirms and queues the connector registration', function () {
    $this->travelTo('2026-12-13 12:00:00');
    Queue::fake([RegisterConnectorJob::class]);
    Http::fake(['oauth.bitrix.info/oauth/token/*' => Http::response(bitrixOAuthTokens())]);

    $response = $this->post(route('bitrix.install'), [
        'AUTH_ID' => 'page-access-token',
        'REFRESH_ID' => 'page-refresh-token',
        'member_id' => 'member-1',
    ]);

    $response->assertOk()->assertSee('BX24.installFinish', false);

    $portal = Portal::sole();

    expect($portal)
        ->member_id->toBe('member-1')
        ->domain->toBe('clinic.bitrix24.ru')
        ->is_active->toBeTrue()
        ->credentials->toEqual([
            'access_token' => 'issued-access-token',
            'refresh_token' => 'issued-refresh-token',
            'expires_at' => 1797166740,
        ]);

    Http::assertSent(fn (Request $request) => str_starts_with($request->url(), 'https://oauth.bitrix.info/oauth/token/')
        && $request['grant_type'] === 'refresh_token'
        && $request['client_id'] === 'local.app-client-id'
        && $request['client_secret'] === 'bitrix-client-secret'
        && $request['refresh_token'] === 'page-refresh-token');

    Queue::assertPushed(RegisterConnectorJob::class, fn (RegisterConnectorJob $job) => $job->portalId === $portal->id);
});

it('returns 403 and stores nothing when the OAuth server rejects the refresh token', function () {
    Queue::fake();
    Http::fake(['oauth.bitrix.info/oauth/token/*' => Http::response(['error' => 'invalid_grant'], 400)]);

    $response = $this->post(route('bitrix.install'), ['REFRESH_ID' => 'forged-refresh-token', 'member_id' => 'member-1']);

    $response->assertForbidden();
    expect(Portal::count())->toBe(0);
    Queue::assertNothingPushed();
});

it('returns 403 when the token belongs to another portal than the request claims', function () {
    Queue::fake();
    Http::fake(['oauth.bitrix.info/oauth/token/*' => Http::response(bitrixOAuthTokens('member-of-token'))]);

    $response = $this->post(route('bitrix.install'), ['REFRESH_ID' => 'page-refresh-token', 'member_id' => 'member-claimed']);

    $response->assertForbidden();
    expect(Portal::count())->toBe(0);
    Queue::assertNothingPushed();
});

it('returns 400 when the request carries no refresh token', function () {
    Queue::fake();

    $response = $this->post(route('bitrix.install'), ['AUTH_ID' => 'page-access-token', 'member_id' => 'member-1']);

    $response->assertBadRequest();
    Queue::assertNothingPushed();
});

it('reactivates a reinstalled portal and keeps its application token', function () {
    $portal = Portal::factory()->inactive()->create(['member_id' => 'member-1', 'domain' => 'old-name.bitrix24.ru']);
    Queue::fake([RegisterConnectorJob::class]);
    Http::fake(['oauth.bitrix.info/oauth/token/*' => Http::response(bitrixOAuthTokens())]);

    $this->post(route('bitrix.install'), ['REFRESH_ID' => 'page-refresh-token', 'member_id' => 'member-1'])->assertOk();

    expect(Portal::count())->toBe(1);
    expect($portal->refresh())
        ->is_active->toBeTrue()
        ->domain->toBe('clinic.bitrix24.ru')
        ->accessToken()->toBe('issued-access-token')
        ->applicationToken()->toBe('bitrix-application-token');
    Queue::assertPushed(RegisterConnectorJob::class);
});

it('stores the application token of an installation that arrives as the ONAPPINSTALL event', function () {
    Queue::fake([RegisterConnectorJob::class]);
    Http::fake(['oauth.bitrix.info/oauth/token/*' => Http::response(bitrixOAuthTokens())]);

    $response = $this->post(route('bitrix.install'), [
        'event' => 'ONAPPINSTALL',
        'auth' => [
            'access_token' => 'event-access-token',
            'refresh_token' => 'event-refresh-token',
            'member_id' => 'member-1',
            'application_token' => 'application-token-from-event',
        ],
    ]);

    $response->assertOk();
    expect(Portal::sole()->applicationToken())->toBe('application-token-from-event');
    Http::assertSent(fn (Request $request) => $request['refresh_token'] === 'event-refresh-token');
    Queue::assertPushed(RegisterConnectorJob::class);
});
