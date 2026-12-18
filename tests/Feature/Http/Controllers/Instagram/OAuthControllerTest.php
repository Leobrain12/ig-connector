<?php

use App\Models\InstagramAccount;
use App\Models\Portal;
use App\Support\SignedState;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

function oauthState(Portal $portal, ?int $line = 3, int $user = 15): string
{
    return SignedState::issue(['portal' => $portal->id, 'line' => $line, 'user' => $user]);
}

/**
 * Fake a finished Meta login: the code is accepted and the business shared the given accounts.
 *
 * @param  list<array{id: string, username: string}>  $accounts
 * @param  array<string, mixed>  $token  Extra fields of the token answer.
 * @param  PromiseInterface|Closure|null  $conversations  Answer to the messaging check; the messages are open unless one is given.
 */
function fakeMetaLogin(
    array $accounts = [['id' => '17841400000000001', 'username' => 'clinic_official']],
    array $token = [],
    PromiseInterface|Closure|null $conversations = null,
): void {
    Http::fake([
        'graph.facebook.com/v27.0/oauth/access_token?*' => Http::response([
            'access_token' => 'business-token',
            'token_type' => 'bearer',
            ...$token,
        ]),
        'graph.facebook.com/v27.0/me/assigned_instagram_accounts?*' => Http::response(['data' => $accounts]),
        'graph.facebook.com/v27.0/*/subscribed_apps' => Http::response(['success' => true]),
        'graph.facebook.com/v27.0/*/conversations?*' => $conversations ?? Http::response(['data' => []]),
    ]);
}

function fakeLineActivation(Portal $portal): void
{
    Http::fake([
        bitrixRestUrl($portal, 'imconnector.activate') => Http::response(['result' => true]),
        bitrixRestUrl($portal, 'imconnector.connector.data.set') => Http::response(['result' => true]),
    ]);
}

describe('start', function () {
    it('redirects to the Meta login with the application id, the login configuration, the callback address and the state', function () {
        $state = oauthState(Portal::factory()->create());

        $response = $this->get(route('instagram.oauth.start', ['state' => $state]));

        $response->assertRedirect();
        $location = (string) $response->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        expect($location)->toStartWith('https://www.facebook.com/dialog/oauth?');
        expect($query)->toBe([
            'client_id' => 'meta-app-id',
            'config_id' => 'meta-login-config-id',
            'display' => 'popup',
            'override_default_response_type' => 'true',
            'redirect_uri' => 'https://connector.test/instagram/oauth/callback',
            'response_type' => 'code',
            'prompt' => 'login',
            'state' => $state,
        ]);
    });

    it('returns 403 for a forged state', function () {
        $this->get(route('instagram.oauth.start', ['state' => 'forged-state']))->assertForbidden();
    });

    it('returns 403 when the state does not name an open line', function () {
        $state = oauthState(Portal::factory()->create(), line: null);

        $this->get(route('instagram.oauth.start', ['state' => $state]))->assertForbidden();
    });
});

describe('callback', function () {
    it('connects the shared account to the open line of the portal named in the state', function () {
        $portal = Portal::factory()->create();
        fakeMetaLogin();
        fakeLineActivation($portal);

        $response = $this->get(route('instagram.oauth.callback', ['code' => 'authorization-code', 'state' => oauthState($portal)]));

        $response->assertOk()->assertSee('@clinic_official')->assertDontSee('Разрешить доступ к сообщениям');

        expect(InstagramAccount::sole())
            ->portal_id->toBe($portal->id)
            ->ig_user_id->toBe('17841400000000001')
            ->username->toBe('clinic_official')
            ->access_token->toBe('business-token')
            ->token_expires_at->toBeNull()
            ->messaging_disabled_at->toBeNull()
            ->line_id->toBe(3)
            ->echo_user_id->toBe(15)
            ->is_active->toBeTrue();

        Http::assertSent(fn (Request $request) => str_starts_with($request->url(), 'https://graph.facebook.com/v27.0/oauth/access_token?')
            && $request['client_id'] === 'meta-app-id'
            && $request['client_secret'] === 'meta-app-secret'
            && $request['redirect_uri'] === 'https://connector.test/instagram/oauth/callback'
            && $request['code'] === 'authorization-code');
        Http::assertSent(fn (Request $request) => str_starts_with($request->url(), 'https://graph.facebook.com/v27.0/me/assigned_instagram_accounts?')
            && $request->hasHeader('Authorization', 'Bearer business-token'));
        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request->url() === 'https://graph.facebook.com/v27.0/17841400000000001/subscribed_apps'
            && $request['subscribed_fields'] === 'messages'
            && $request->hasHeader('Authorization', 'Bearer business-token'));
        Http::assertSent(fn (Request $request) => $request->url() === bitrixRestUrl($portal, 'imconnector.activate')
            && $request['CONNECTOR'] === 'igc_direct'
            && $request['LINE'] === 3
            && $request['ACTIVE'] === 1);
        Http::assertSent(fn (Request $request) => $request->url() === bitrixRestUrl($portal, 'imconnector.connector.data.set')
            && $request['LINE'] === 3
            && $request['DATA'] === [
                'id' => '17841400000000001',
                'url' => 'https://www.instagram.com/clinic_official',
                'url_im' => 'https://ig.me/m/clinic_official',
                'name' => '@clinic_official',
            ]);
    });

    it('stores the end of the token lifetime when the login configuration limits it', function () {
        $this->travelTo('2026-12-13 12:00:00');
        $portal = Portal::factory()->create();
        fakeMetaLogin(token: ['expires_in' => 5184000]);
        fakeLineActivation($portal);

        $this->get(route('instagram.oauth.callback', ['code' => 'authorization-code', 'state' => oauthState($portal)]))
            ->assertOk();

        expect(InstagramAccount::sole()->token_expires_at->toDateTimeString())->toBe('2027-02-11 12:00:00');
    });

    it('returns 403 for a forged state and connects nothing', function () {
        Http::fake();

        $this->get(route('instagram.oauth.callback', ['code' => 'authorization-code', 'state' => 'forged-state']))
            ->assertForbidden();

        expect(InstagramAccount::count())->toBe(0);
        Http::assertNothingSent();
    });

    it('returns 400 when the owner of the account refused access', function () {
        $portal = Portal::factory()->create();
        Http::fake();

        $response = $this->get(route('instagram.oauth.callback', [
            'error' => 'access_denied',
            'error_reason' => 'user_denied',
            'state' => oauthState($portal),
        ]));

        $response->assertBadRequest()->assertSee('Meta не выдала доступ');
        Http::assertNothingSent();
    });

    it('returns 502 and creates no account when Meta rejects the authorization code', function () {
        $portal = Portal::factory()->create();
        Http::fake([
            'graph.facebook.com/v27.0/oauth/access_token?*' => Http::response(['error' => [
                'message' => 'This authorization code has been used.',
                'type' => 'OAuthException',
                'code' => 100,
                'error_subcode' => 36009,
            ]], 400),
        ]);

        $response = $this->get(route('instagram.oauth.callback', ['code' => 'used-code', 'state' => oauthState($portal)]));

        $response->assertStatus(502)->assertSee('This authorization code has been used.');
        expect(InstagramAccount::count())->toBe(0);
    });

    it('returns 502 and keeps the app secret out of the error when Meta is unreachable', function () {
        $portal = Portal::factory()->create();
        Http::fake([
            'graph.facebook.com/v27.0/oauth/access_token?*' => fn (Request $request) => throw new ConnectionException(
                'cURL error 28: Operation timed out for '.$request->url(),
            ),
        ]);

        $response = $this->get(route('instagram.oauth.callback', ['code' => 'authorization-code', 'state' => oauthState($portal)]));

        $response->assertStatus(502)
            ->assertSee('Instagram oauth/access_token is unreachable.')
            ->assertDontSee('meta-app-secret');
    });

    it('returns 422 and connects nothing when the business shared no Instagram account', function () {
        $portal = Portal::factory()->create();
        fakeMetaLogin(accounts: []);

        $response = $this->get(route('instagram.oauth.callback', ['code' => 'authorization-code', 'state' => oauthState($portal)]));

        $response->assertUnprocessable()->assertSee('Meta не передала ни одного аккаунта Instagram');
        expect(InstagramAccount::count())->toBe(0);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'subscribed_apps'));
    });

    it('returns 422 naming the accounts when the business shared several accounts that serve no line yet', function () {
        $portal = Portal::factory()->create();
        fakeMetaLogin(accounts: [
            ['id' => '17841400000000001', 'username' => 'clinic_official'],
            ['id' => '17841400000000002', 'username' => 'clinic_kids'],
        ]);

        $response = $this->get(route('instagram.oauth.callback', ['code' => 'authorization-code', 'state' => oauthState($portal)]));

        $response->assertUnprocessable()->assertSee('@clinic_official, @clinic_kids');
        expect(InstagramAccount::count())->toBe(0);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'subscribed_apps'));
    });

    it('connects the only shared account that does not serve another line and leaves the other one on its line', function () {
        $portal = Portal::factory()->create();
        $connectedEarlier = InstagramAccount::factory()->for($portal)->create([
            'ig_user_id' => '17841400000000001',
            'line_id' => 5,
            'access_token' => 'earlier-token',
        ]);
        fakeMetaLogin(accounts: [
            ['id' => '17841400000000001', 'username' => 'clinic_official'],
            ['id' => '17841400000000002', 'username' => 'clinic_kids'],
        ]);
        fakeLineActivation($portal);

        $this->get(route('instagram.oauth.callback', ['code' => 'authorization-code', 'state' => oauthState($portal)]))
            ->assertOk()
            ->assertSee('@clinic_kids');

        expect(InstagramAccount::query()->where('ig_user_id', '17841400000000002')->sole())
            ->is_active->toBeTrue()
            ->line_id->toBe(3);
        expect($connectedEarlier->refresh())
            ->is_active->toBeTrue()
            ->line_id->toBe(5)
            ->access_token->toBe('earlier-token');
    });

    it('connects the account of the line again when the business also shared an account that serves another line', function () {
        $portal = Portal::factory()->create();
        $accountOfTheLine = InstagramAccount::factory()->for($portal)->create([
            'ig_user_id' => '17841400000000001',
            'line_id' => 3,
            'access_token' => 'earlier-token',
        ]);
        InstagramAccount::factory()->for($portal)->create(['ig_user_id' => '17841400000000002', 'line_id' => 5]);
        fakeMetaLogin(accounts: [
            ['id' => '17841400000000001', 'username' => 'clinic_official'],
            ['id' => '17841400000000002', 'username' => 'clinic_kids'],
        ]);
        fakeLineActivation($portal);

        $this->get(route('instagram.oauth.callback', ['code' => 'authorization-code', 'state' => oauthState($portal)]))
            ->assertOk()
            ->assertSee('@clinic_official');

        expect($accountOfTheLine->refresh())
            ->is_active->toBeTrue()
            ->line_id->toBe(3)
            ->access_token->toBe('business-token');
    });

    it('returns 502 and leaves the account inactive when Bitrix24 refuses to activate the line', function () {
        $portal = Portal::factory()->create();
        fakeMetaLogin();
        Http::fake([
            bitrixRestUrl($portal, 'imconnector.activate') => Http::response([
                'error' => 'CONNECTOR_NOT_FOUND',
                'error_description' => 'Connector is not registered',
            ], 400),
        ]);

        $response = $this->get(route('instagram.oauth.callback', ['code' => 'authorization-code', 'state' => oauthState($portal)]));

        $response->assertStatus(502);
        expect(InstagramAccount::sole())
            ->is_active->toBeFalse()
            ->line_id->toBeNull()
            ->access_token->toBeNull();
    });

    it('disconnects the account that served the line before', function () {
        $portal = Portal::factory()->create();
        $previous = InstagramAccount::factory()->for($portal)->create([
            'ig_user_id' => '17841400000000009',
            'line_id' => 3,
            'access_token' => 'previous-token',
        ]);
        fakeMetaLogin();
        fakeLineActivation($portal);

        $this->get(route('instagram.oauth.callback', ['code' => 'authorization-code', 'state' => oauthState($portal)]))
            ->assertOk();

        expect($previous->refresh())->is_active->toBeFalse()->line_id->toBeNull();
        expect(InstagramAccount::query()->where('ig_user_id', '17841400000000001')->sole())
            ->is_active->toBeTrue()
            ->line_id->toBe(3);
        Http::assertSent(fn (Request $request) => $request->method() === 'DELETE'
            && $request->url() === 'https://graph.facebook.com/v27.0/17841400000000009/subscribed_apps'
            && $request->hasHeader('Authorization', 'Bearer previous-token'));
    });

    it('moves an account that served another line and switches the connector off there', function () {
        $portal = Portal::factory()->create();
        $account = InstagramAccount::factory()->for($portal)->create(['ig_user_id' => '17841400000000001', 'line_id' => 5]);
        fakeMetaLogin();
        fakeLineActivation($portal);

        $this->get(route('instagram.oauth.callback', ['code' => 'authorization-code', 'state' => oauthState($portal)]))
            ->assertOk();

        expect(InstagramAccount::count())->toBe(1);
        expect($account->refresh())->is_active->toBeTrue()->line_id->toBe(3)->access_token->toBe('business-token');
        Http::assertSent(fn (Request $request) => $request->url() === bitrixRestUrl($portal, 'imconnector.activate')
            && $request['LINE'] === 5
            && $request['ACTIVE'] === 0);
    });

    it('forgets that access was lost when the account is connected again', function () {
        $portal = Portal::factory()->create();
        $account = InstagramAccount::factory()->for($portal)->withLostAccess()->create([
            'ig_user_id' => '17841400000000001',
            'line_id' => 3,
        ]);
        fakeMetaLogin();
        fakeLineActivation($portal);

        $this->get(route('instagram.oauth.callback', ['code' => 'authorization-code', 'state' => oauthState($portal)]))
            ->assertOk();

        expect($account->refresh())
            ->access_lost_at->toBeNull()
            ->access_token->toBe('business-token');
    });

    it('connects the account and explains how to open its messages when the owner keeps them closed to connected applications', function () {
        $this->travelTo('2026-12-18 12:00:00');
        $portal = Portal::factory()->create();
        fakeMetaLogin(conversations: instagramMessagingDisabled());
        fakeLineActivation($portal);

        $response = $this->get(route('instagram.oauth.callback', ['code' => 'authorization-code', 'state' => oauthState($portal)]));

        $response->assertOk()
            ->assertSee('@clinic_official')
            ->assertSee('Разрешить доступ к сообщениям');

        expect(InstagramAccount::sole())
            ->messaging_disabled_at->toDateTimeString()->toBe('2026-12-18 12:00:00')
            ->is_active->toBeTrue()
            ->line_id->toBe(3);
        Http::assertSent(fn (Request $request) => $request->method() === 'GET'
            && str_starts_with($request->url(), 'https://graph.facebook.com/v27.0/17841400000000001/conversations?')
            && $request['platform'] === 'instagram'
            && $request->hasHeader('Authorization', 'Bearer business-token'));
    });

    it('connects the account without a messaging warning when the messaging check fails for another reason', function (array $error, int $status) {
        $portal = Portal::factory()->create();
        fakeMetaLogin(conversations: Http::response(['error' => $error], $status));
        fakeLineActivation($portal);

        $response = $this->get(route('instagram.oauth.callback', ['code' => 'authorization-code', 'state' => oauthState($portal)]));

        $response->assertOk()
            ->assertSee('@clinic_official')
            ->assertDontSee('Разрешить доступ к сообщениям');

        expect(InstagramAccount::sole())
            ->messaging_disabled_at->toBeNull()
            ->is_active->toBeTrue();
    })->with([
        'another permission is refused' => [['message' => '(#200) Permissions error', 'type' => 'OAuthException', 'code' => 200], 403],
        'Instagram is temporarily unavailable' => [['message' => 'An unexpected error has occurred.', 'code' => 2], 503],
    ]);

    it('connects the account without a messaging warning when Instagram is unreachable during the messaging check', function () {
        $portal = Portal::factory()->create();
        fakeMetaLogin(conversations: fn (Request $request) => throw new ConnectionException(
            'cURL error 28: Operation timed out for '.$request->url(),
        ));
        fakeLineActivation($portal);

        $response = $this->get(route('instagram.oauth.callback', ['code' => 'authorization-code', 'state' => oauthState($portal)]));

        $response->assertOk()
            ->assertSee('@clinic_official')
            ->assertDontSee('Разрешить доступ к сообщениям');

        expect(InstagramAccount::sole())
            ->messaging_disabled_at->toBeNull()
            ->is_active->toBeTrue();
    });
});
