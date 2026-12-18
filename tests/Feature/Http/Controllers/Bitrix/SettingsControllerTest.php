<?php

use App\Models\InstagramAccount;
use App\Models\Portal;
use App\Support\SignedState;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * Fake the two calls that confirm a user token: the application it was issued for and its owner.
 */
function fakePlacementCheck(Portal $portal, string $appCode = 'local.app-client-id', string $userId = '15'): void
{
    Http::fake([
        bitrixRestUrl($portal, 'app.info') => Http::response(['result' => ['ID' => '11', 'CODE' => $appCode]]),
        bitrixRestUrl($portal, 'profile') => Http::response(['result' => ['ID' => $userId, 'ADMIN' => true]]),
    ]);
}

/**
 * The fields Bitrix24 posts when it opens the connector settings of an open line.
 *
 * @return array<string, string>
 */
function placementRequest(Portal $portal, int $line = 3): array
{
    return [
        'member_id' => $portal->member_id,
        'AUTH_ID' => 'user-access-token',
        'PLACEMENT' => 'SETTING_CONNECTOR',
        'PLACEMENT_OPTIONS' => (string) json_encode(['LINE' => $line, 'ACTIVE_STATUS' => 0]),
    ];
}

function settingsToken(Portal $portal, ?int $line = 3, int $user = 15): string
{
    return SignedState::issue(['portal' => $portal->id, 'line' => $line, 'user' => $user]);
}

describe('show', function () {
    it('offers to connect Instagram when Bitrix24 opens the settings of a line without an account', function () {
        $portal = Portal::factory()->create();
        fakePlacementCheck($portal);

        $response = $this->post(route('bitrix.settings.show'), placementRequest($portal));

        $response->assertOk()->assertSee('Подключить Instagram');

        preg_match('/oauth\/start\?state=([A-Za-z0-9_\-]+)/', (string) $response->getContent(), $matches);

        expect(SignedState::read($matches[1] ?? null))->toBe(['portal' => $portal->id, 'line' => 3, 'user' => 15]);
        Http::assertSent(fn (Request $request) => $request->url() === bitrixRestUrl($portal, 'app.info')
            && $request['auth'] === 'user-access-token');
    });

    it('returns 403 when the portal does not accept the access token', function () {
        $portal = Portal::factory()->create();
        Http::fake([
            bitrixRestUrl($portal, 'app.info') => Http::response(['error' => 'invalid_token', 'error_description' => 'Unable to get application by token'], 401),
        ]);

        $this->post(route('bitrix.settings.show'), placementRequest($portal))->assertForbidden();
    });

    it('returns 403 when the access token was issued for another application', function () {
        $portal = Portal::factory()->create();
        fakePlacementCheck($portal, appCode: 'local.another-application');

        $this->post(route('bitrix.settings.show'), placementRequest($portal))->assertForbidden();
    });

    it('returns 403 for a portal that did not install the application', function () {
        $portal = Portal::factory()->make();

        $this->post(route('bitrix.settings.show'), placementRequest($portal))->assertForbidden();
    });

    it('returns 403 for a portal that removed the application', function () {
        $portal = Portal::factory()->inactive()->create();

        $this->post(route('bitrix.settings.show'), placementRequest($portal))->assertForbidden();
    });

    it('shows the connected account when the page is reopened with the settings token', function () {
        $portal = Portal::factory()->create();
        InstagramAccount::factory()->for($portal)->create(['line_id' => 3, 'username' => 'clinic_official']);

        $response = $this->get(route('bitrix.settings.show', ['token' => settingsToken($portal)]));

        $response->assertOk()->assertSee('@clinic_official')->assertDontSee('Подключить Instagram');
    });

    it('warns that Meta no longer gives access to the connected account', function () {
        $portal = Portal::factory()->create();
        InstagramAccount::factory()->for($portal)->withLostAccess()->create(['line_id' => 3]);

        $response = $this->get(route('bitrix.settings.show', ['token' => settingsToken($portal)]));

        $response->assertOk()->assertSee('Meta больше не даёт доступ к аккаунту');
    });

    it('warns that the account has to be connected again when its token ends within two weeks', function () {
        $this->travelTo('2026-12-13 12:00:00');
        $portal = Portal::factory()->create();
        InstagramAccount::factory()->for($portal)->withTokenExpiringSoon()->create(['line_id' => 3]);

        $response = $this->get(route('bitrix.settings.show', ['token' => settingsToken($portal)]));

        $response->assertOk()
            ->assertSee('Доступ действует до 16.12.2026 и сам не продлевается')
            ->assertDontSee('Meta больше не даёт доступ к аккаунту');
    });

    it('shows no access warning for an account whose token has no lifetime', function () {
        $portal = Portal::factory()->create();
        InstagramAccount::factory()->for($portal)->create(['line_id' => 3]);

        $response = $this->get(route('bitrix.settings.show', ['token' => settingsToken($portal)]));

        $response->assertOk()
            ->assertDontSee('Доступ действует до')
            ->assertDontSee('Meta больше не даёт доступ к аккаунту');
    });

    it('explains how to open the messages while Instagram still refuses to show them to the connector', function () {
        $this->travelTo('2026-12-18 12:00:00');
        $portal = Portal::factory()->create();
        $account = InstagramAccount::factory()->for($portal)->withMessagingDisabled()->create([
            'ig_user_id' => '17841400000000001',
            'line_id' => 3,
        ]);
        Http::fake(['graph.facebook.com/v27.0/17841400000000001/conversations?*' => instagramMessagingDisabled()]);

        $response = $this->get(route('bitrix.settings.show', ['token' => settingsToken($portal)]));

        $response->assertOk()
            ->assertSee('Разрешить доступ к сообщениям')
            ->assertSee('Проверить снова');

        expect($account->refresh()->messaging_disabled_at->toDateTimeString())->toBe('2026-12-17 12:00:00');
        Http::assertSent(fn (Request $request) => str_starts_with($request->url(), 'https://graph.facebook.com/v27.0/17841400000000001/conversations?')
            && $request->hasHeader('Authorization', 'Bearer instagram-access-token'));
    });

    it('drops the messaging warning once Instagram shows the messages of the account', function () {
        $portal = Portal::factory()->create();
        $account = InstagramAccount::factory()->for($portal)->withMessagingDisabled()->create([
            'ig_user_id' => '17841400000000001',
            'line_id' => 3,
            'username' => 'clinic_official',
        ]);
        Http::fake(['graph.facebook.com/v27.0/17841400000000001/conversations?*' => Http::response(['data' => []])]);

        $response = $this->get(route('bitrix.settings.show', ['token' => settingsToken($portal)]));

        $response->assertOk()
            ->assertSee('@clinic_official')
            ->assertDontSee('Разрешить доступ к сообщениям');

        expect($account->refresh()->messaging_disabled_at)->toBeNull();
    });

    it('keeps the messaging warning when the check cannot be repeated', function () {
        $this->travelTo('2026-12-18 12:00:00');
        $portal = Portal::factory()->create();
        $account = InstagramAccount::factory()->for($portal)->withMessagingDisabled()->create([
            'ig_user_id' => '17841400000000001',
            'line_id' => 3,
        ]);
        Http::fake([
            'graph.facebook.com/v27.0/17841400000000001/conversations?*' => Http::response([
                'error' => ['message' => 'An unexpected error has occurred.', 'code' => 2],
            ], 503),
        ]);

        $response = $this->get(route('bitrix.settings.show', ['token' => settingsToken($portal)]));

        $response->assertOk()->assertSee('Разрешить доступ к сообщениям');

        expect($account->refresh()->messaging_disabled_at->toDateTimeString())->toBe('2026-12-17 12:00:00');
    });

    it('shows only the lost access warning for an account that also keeps its messages closed', function () {
        $portal = Portal::factory()->create();
        InstagramAccount::factory()->for($portal)->withLostAccess()->withMessagingDisabled()->create(['line_id' => 3]);

        $response = $this->get(route('bitrix.settings.show', ['token' => settingsToken($portal)]));

        $response->assertOk()
            ->assertSee('Meta больше не даёт доступ к аккаунту')
            ->assertDontSee('Разрешить доступ к сообщениям');
    });

    it('says the server is not configured instead of offering the login when the login configuration id is missing', function () {
        config(['connector.instagram.config_id' => null]);
        $portal = Portal::factory()->create();

        $response = $this->get(route('bitrix.settings.show', ['token' => settingsToken($portal)]));

        $response->assertOk()->assertSee('META_LOGIN_CONFIG_ID')->assertDontSee('Подключить Instagram');
    });

    it('does not show an account that another portal connected to a line with the same number', function () {
        $portal = Portal::factory()->create();
        InstagramAccount::factory()->create(['line_id' => 3, 'username' => 'foreign_account']);

        $response = $this->get(route('bitrix.settings.show', ['token' => settingsToken($portal)]));

        $response->assertOk()->assertDontSee('foreign_account')->assertSee('Подключить Instagram');
    });

    it('returns 403 for an expired settings token', function () {
        $portal = Portal::factory()->create();
        $token = settingsToken($portal);

        $this->travel(3)->hours();

        $this->get(route('bitrix.settings.show', ['token' => $token]))->assertForbidden();
    });

    it('escapes the account name on the page', function () {
        $portal = Portal::factory()->create();
        InstagramAccount::factory()->for($portal)->create(['line_id' => 3, 'username' => '<script>alert(1)</script>']);

        $response = $this->get(route('bitrix.settings.show', ['token' => settingsToken($portal)]));

        $response->assertOk()->assertDontSee('<script>alert(1)</script>', false);
    });
});

describe('updateEchoUser', function () {
    it('saves the employee who Instagram-app replies are shown as', function () {
        $portal = Portal::factory()->create();
        $account = InstagramAccount::factory()->for($portal)->create(['line_id' => 3, 'echo_user_id' => 15]);

        $response = $this->post(route('bitrix.settings.echo-user'), ['token' => settingsToken($portal), 'echo_user_id' => '42']);

        $response->assertRedirectContains('/bitrix/settings?token=');
        expect($account->refresh()->echo_user_id)->toBe(42);
    });

    it('returns 422 with an explanation when the employee id is not a positive number', function () {
        $portal = Portal::factory()->create();
        $account = InstagramAccount::factory()->for($portal)->create(['line_id' => 3, 'echo_user_id' => 15]);

        $response = $this->post(route('bitrix.settings.echo-user'), ['token' => settingsToken($portal), 'echo_user_id' => 'director']);

        $response->assertUnprocessable()->assertSee('Укажите ID сотрудника Битрикс24');
        expect($account->refresh()->echo_user_id)->toBe(15);
    });

    it('returns 404 when the line has no connected account', function () {
        $portal = Portal::factory()->create();

        $this->post(route('bitrix.settings.echo-user'), ['token' => settingsToken($portal), 'echo_user_id' => '42'])
            ->assertNotFound();
    });

    it('returns 403 for a forged settings token', function () {
        $this->post(route('bitrix.settings.echo-user'), ['token' => 'forged-token', 'echo_user_id' => '42'])
            ->assertForbidden();
    });
});

describe('disconnect', function () {
    it('disconnects the account, turns off its webhooks and switches the connector off on the line', function () {
        $portal = Portal::factory()->create();
        $account = InstagramAccount::factory()->for($portal)->create(['ig_user_id' => '17841400000000001', 'line_id' => 3]);
        Http::fake([
            'graph.facebook.com/v27.0/17841400000000001/subscribed_apps' => Http::response(['success' => true]),
            bitrixRestUrl($portal, 'imconnector.activate') => Http::response(['result' => true]),
        ]);

        $response = $this->post(route('bitrix.settings.disconnect'), ['token' => settingsToken($portal)]);

        $response->assertRedirectContains('/bitrix/settings?token=');
        expect($account->refresh())
            ->is_active->toBeFalse()
            ->line_id->toBeNull()
            ->access_token->toBeNull();
        Http::assertSent(fn (Request $request) => $request->method() === 'DELETE'
            && $request->url() === 'https://graph.facebook.com/v27.0/17841400000000001/subscribed_apps'
            && $request->hasHeader('Authorization', 'Bearer instagram-access-token'));
        Http::assertSent(fn (Request $request) => $request->url() === bitrixRestUrl($portal, 'imconnector.activate')
            && $request['CONNECTOR'] === 'igc_direct'
            && $request['LINE'] === 3
            && $request['ACTIVE'] === 0);
    });

    it('disconnects the account even when Instagram and Bitrix24 are unreachable', function () {
        $portal = Portal::factory()->create();
        $account = InstagramAccount::factory()->for($portal)->create(['ig_user_id' => '17841400000000001', 'line_id' => 3]);
        Http::fake([
            'graph.facebook.com/v27.0/17841400000000001/subscribed_apps' => Http::response(['error' => ['message' => 'Service unavailable', 'code' => 2]], 503),
            bitrixRestUrl($portal, 'imconnector.activate') => Http::response(['error' => 'INTERNAL_SERVER_ERROR'], 500),
        ]);

        $this->post(route('bitrix.settings.disconnect'), ['token' => settingsToken($portal)])->assertRedirect();

        expect($account->refresh()->is_active)->toBeFalse();
    });

    it('returns 403 for a forged settings token and keeps the account', function () {
        $account = InstagramAccount::factory()->create(['line_id' => 3]);

        $this->post(route('bitrix.settings.disconnect'), ['token' => 'forged-token'])->assertForbidden();

        expect($account->refresh()->is_active)->toBeTrue();
    });
});
