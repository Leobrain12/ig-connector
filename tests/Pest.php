<?php

use App\Models\Portal;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test case
|--------------------------------------------------------------------------
|
| Feature tests run against the real database and never reach the network:
| every outbound request must be faked by the test that expects it.
|
*/

pest()->extend(TestCase::class)
    ->use(LazilyRefreshDatabase::class)
    ->beforeEach(function () {
        Http::preventStrayRequests();

        config([
            'connector.bitrix.client_id' => 'local.app-client-id',
            'connector.bitrix.client_secret' => 'bitrix-client-secret',
            'connector.bitrix.app_code' => 'local.app-client-id',
            'connector.bitrix.application_token' => null,
            'connector.bitrix.connector.id' => 'igc_direct',
            'connector.instagram.app_id' => 'meta-app-id',
            'connector.instagram.app_secret' => 'meta-app-secret',
            'connector.instagram.config_id' => 'meta-login-config-id',
            'connector.instagram.verify_token' => 'instagram-verify-token',
            'connector.instagram.graph_url' => 'https://graph.facebook.com',
            'connector.instagram.graph_version' => 'v27.0',
            'connector.instagram.webhook_fields' => ['messages'],
            'connector.instagram.human_agent.enabled' => false,
        ]);
    })
    ->in('Feature');

pest()->extend(TestCase::class)->in('Unit');

/*
|--------------------------------------------------------------------------
| Helpers
|--------------------------------------------------------------------------
*/

/**
 * Address of a REST method of a portal, as the HTTP fake matches it.
 */
function bitrixRestUrl(Portal $portal, string $method): string
{
    return "https://{$portal->domain}/rest/{$method}.json";
}

/**
 * A Bitrix24 event as the portal posts it, signed with the application token of the portal factory.
 *
 * @param  array<string, mixed>  $auth
 * @return array<string, mixed>
 */
function bitrixEventPayload(Portal $portal, string $event, mixed $data, array $auth = []): array
{
    return [
        'event' => $event,
        'data' => $data,
        'ts' => '1797163200',
        'auth' => [
            'access_token' => 'operator-access-token',
            'domain' => $portal->domain,
            'member_id' => $portal->member_id,
            'application_token' => 'bitrix-application-token',
            ...$auth,
        ],
    ];
}

/**
 * A Meta notification with one messaging item for the given Instagram account.
 *
 * @param  array<string, mixed>  $messaging
 * @return array<string, mixed>
 */
function instagramNotification(string $accountId, array $messaging): array
{
    return [
        'object' => 'instagram',
        'entry' => [['id' => $accountId, 'time' => 1797163200, 'messaging' => [$messaging]]],
    ];
}

/**
 * Post a Meta notification the way Meta does: raw JSON signed with the app secret.
 *
 * @param  array<string, mixed>  $payload
 * @param  string|false|null  $signature  Null signs correctly, false sends no signature.
 */
function postInstagramNotification(array $payload, string|false|null $signature = null): TestResponse
{
    $body = (string) json_encode($payload);
    $server = ['CONTENT_TYPE' => 'application/json'];

    if ($signature !== false) {
        $server['HTTP_X_HUB_SIGNATURE_256'] = $signature ?? 'sha256='.hash_hmac('sha256', $body, 'meta-app-secret');
    }

    return test()->call('POST', route('instagram.webhook.receive'), [], [], [], $server, $body);
}

/**
 * Answer of Instagram to the messaging check of an account whose owner keeps Direct messages
 * closed to connected applications: the "Allow access to messages" switch of the app is off.
 */
function instagramMessagingDisabled(): PromiseInterface
{
    return Http::response(['error' => [
        'message' => '(#200) The account owner has disabled access to Instagram Direct Messaging Outside of Instagram App.',
        'type' => 'OAuthException',
        'code' => 200,
    ]], 403);
}

/**
 * Id of a message as the Send API and the Graph API give it: the name
 * `new_ig_dm_item:1:IGMessageID:17841400000000001:<dialog>:<message>`, packed the way Meta packs ids.
 */
function instagramGraphMessageId(): string
{
    return 'bmV3X2lnX2RtX2l0ZAW06MTpJR01lc3NhZA2VJRDoxNzg0MTQwMDAwMDAwMDAwMTozNDAyODIzNjY4NDE3MTAzMDAwMDAwMDAwMDAwMDAwMDAwMDAwMDE6MzMxNjAzNzAxNDY1Mjg3NzIzNjY3NTczNjMxMDE3MjAwMDEZD';
}

/**
 * Id of that same message as a webhook gives it: `ig_dm_item:…` with the same numbers.
 */
function instagramWebhookMessageId(): string
{
    return 'aWdfZAG1faXRlbToxOklHTWVzc2FnZAUlEOjE3ODQxNDAwMDAwMDAwMDAxOjM0MDI4MjM2Njg0MTcxMDMwMDAwMDAwMDAwMDAwMDAwMDAwMDAwMTozMzE2MDM3MDE0NjUyODc3MjM2Njc1NzM2MzEwMTcyMDAwMQZDZD';
}

/**
 * Answer of `imconnector.send.messages` that accepts every chat message handed over.
 *
 * @param  list<int>|null  ...$filesTaken  For each chat message, the ids of the files Bitrix24 downloaded
 *                                         for it: an empty list when it downloaded none. Null, or no
 *                                         argument at all, gives one message whose answer lists no files.
 * @return array<string, mixed>
 */
function bitrixMessageAccepted(int $chatId, ?array ...$filesTaken): array
{
    return ['result' => [
        'SUCCESS' => true,
        'DATA' => ['RESULT' => array_map(fn (?array $files): array => [
            'SUCCESS' => true,
            'session' => ['ID' => '77', 'CHAT_ID' => (string) $chatId],
            ...($files === null ? [] : ['message' => ['files' => $files]]),
        ], $filesTaken === [] ? [null] : array_values($filesTaken))],
    ]];
}
