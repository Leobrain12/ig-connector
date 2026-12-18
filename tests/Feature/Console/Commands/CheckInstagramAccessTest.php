<?php

use App\Models\InstagramAccount;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * A connected account Meta is asked about at `graph.facebook.com/v27.0/17841400000000001`.
 *
 * @param  array<string, mixed>  $attributes
 */
function checkedAccount(array $attributes = [], bool $accessLost = false): InstagramAccount
{
    return InstagramAccount::factory()
        ->when($accessLost, fn ($factory) => $factory->withLostAccess())
        ->create(['ig_user_id' => '17841400000000001', ...$attributes]);
}

it('confirms the access with the token of the account and takes the current username', function () {
    $account = checkedAccount(['username' => 'clinic_old_name']);
    Http::fake([
        'graph.facebook.com/v27.0/17841400000000001?*' => Http::response([
            'id' => '17841400000000001',
            'username' => 'clinic_official',
        ]),
        'graph.facebook.com/v27.0/17841400000000001/conversations?*' => Http::response(['data' => []]),
    ]);

    $this->artisan('instagram:check-access')->assertSuccessful();

    expect($account->refresh())
        ->username->toBe('clinic_official')
        ->access_lost_at->toBeNull()
        ->messaging_disabled_at->toBeNull();
    Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer instagram-access-token')
        && ! str_contains($request->url(), 'instagram-access-token'));
});

it('fails and remembers when Meta refused the access', function (array $error) {
    $this->travelTo('2026-12-13 03:30:00');
    $account = checkedAccount();
    Http::fake(['graph.facebook.com/v27.0/17841400000000001?*' => Http::response(['error' => $error], 400)]);

    $this->artisan('instagram:check-access')->assertFailed();

    expect($account->refresh())
        ->access_lost_at->toDateTimeString()->toBe('2026-12-13 03:30:00')
        ->is_active->toBeTrue();
})->with([
    'the token is revoked' => [
        ['message' => 'Error validating access token: The session has been invalidated.', 'type' => 'OAuthException', 'code' => 190],
    ],
    'the account is not available to the application any more' => [
        ['message' => '(#10) Access is denied because the instagram account type is not business or creator.', 'code' => 10],
    ],
]);

it('keeps the date the access was first lost', function () {
    $this->travelTo('2026-12-13 03:30:00');
    $account = checkedAccount(accessLost: true);
    Http::fake([
        'graph.facebook.com/v27.0/17841400000000001?*' => Http::response([
            'error' => ['message' => 'Error validating access token: The session has been invalidated.', 'code' => 190],
        ], 400),
    ]);

    $this->artisan('instagram:check-access')->assertFailed();

    expect($account->refresh()->access_lost_at->toDateTimeString())->toBe('2026-12-12 03:30:00');
});

it('forgets the lost access once Meta answers for the account again', function () {
    $account = checkedAccount(accessLost: true);
    Http::fake([
        'graph.facebook.com/v27.0/17841400000000001?*' => Http::response([
            'id' => '17841400000000001',
            'username' => 'clinic_official',
        ]),
        'graph.facebook.com/v27.0/17841400000000001/conversations?*' => Http::response(['data' => []]),
    ]);

    $this->artisan('instagram:check-access')->assertSuccessful();

    expect($account->refresh()->access_lost_at)->toBeNull();
});

it('fails and remembers when the owner keeps the messages of the account closed to connected applications', function () {
    $this->travelTo('2026-12-18 03:30:00');
    $account = checkedAccount();
    Http::fake([
        'graph.facebook.com/v27.0/17841400000000001?*' => Http::response([
            'id' => '17841400000000001',
            'username' => 'clinic_official',
        ]),
        'graph.facebook.com/v27.0/17841400000000001/conversations?*' => instagramMessagingDisabled(),
    ]);

    $this->artisan('instagram:check-access')
        ->expectsOutputToContain('keeps its messages closed to connected applications')
        ->assertFailed();

    expect($account->refresh())
        ->messaging_disabled_at->toDateTimeString()->toBe('2026-12-18 03:30:00')
        ->access_lost_at->toBeNull()
        ->is_active->toBeTrue();
    Http::assertSent(fn (Request $request) => str_starts_with($request->url(), 'https://graph.facebook.com/v27.0/17841400000000001/conversations?')
        && $request->hasHeader('Authorization', 'Bearer instagram-access-token'));
});

it('forgets that the messages were closed once Instagram shows them again', function () {
    $account = InstagramAccount::factory()->withMessagingDisabled()->create(['ig_user_id' => '17841400000000001']);
    Http::fake([
        'graph.facebook.com/v27.0/17841400000000001?*' => Http::response([
            'id' => '17841400000000001',
            'username' => 'clinic_official',
        ]),
        'graph.facebook.com/v27.0/17841400000000001/conversations?*' => Http::response(['data' => []]),
    ]);

    $this->artisan('instagram:check-access')->assertSuccessful();

    expect($account->refresh()->messaging_disabled_at)->toBeNull();
});

it('fails without marking the account when the messaging check is refused for another reason', function () {
    $account = checkedAccount();
    Http::fake([
        'graph.facebook.com/v27.0/17841400000000001?*' => Http::response([
            'id' => '17841400000000001',
            'username' => 'clinic_official',
        ]),
        'graph.facebook.com/v27.0/17841400000000001/conversations?*' => Http::response([
            'error' => ['message' => '(#200) Permissions error', 'type' => 'OAuthException', 'code' => 200],
        ], 403),
    ]);

    $this->artisan('instagram:check-access')->assertFailed();

    expect($account->refresh())
        ->messaging_disabled_at->toBeNull()
        ->access_lost_at->toBeNull();
});

it('fails without marking the account when Meta is temporarily unavailable', function () {
    $account = checkedAccount();
    Http::fake([
        'graph.facebook.com/v27.0/17841400000000001?*' => Http::response([
            'error' => ['message' => 'An unexpected error has occurred.', 'code' => 2],
        ], 503),
    ]);

    $this->artisan('instagram:check-access')->assertFailed();

    expect($account->refresh()->access_lost_at)->toBeNull();
});

it('fails without marking the account and without printing the token when Meta is unreachable', function () {
    $account = checkedAccount();
    Http::fake([
        'graph.facebook.com/v27.0/17841400000000001?*' => fn (Request $request) => throw new ConnectionException(
            'cURL error 28: Operation timed out for '.$request->url().' with Bearer instagram-access-token',
        ),
    ]);

    $this->artisan('instagram:check-access')
        ->expectsOutputToContain('Instagram account is unreachable.')
        ->doesntExpectOutputToContain('instagram-access-token')
        ->assertFailed();

    expect($account->refresh()->access_lost_at)->toBeNull();
});

it('skips a disconnected account', function () {
    InstagramAccount::factory()->disconnected()->create();
    Http::fake();

    $this->artisan('instagram:check-access')->assertSuccessful();

    Http::assertNothingSent();
});
