<?php

namespace App\Clients;

use App\Exceptions\InstagramApiException;
use App\Models\InstagramAccount;
use App\Support\InstagramMessageId;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Client of the Instagram API with Unified login (graph.facebook.com).
 *
 * A business connects through Facebook Login for Business and the application gets a
 * business integration system user access token. It belongs to the business portfolio
 * of the client, so `/me` is that system user: every request names the Instagram
 * professional account in its path instead.
 */
class InstagramClient
{
    /**
     * How long passing a file on may take: a video is read from Meta at the speed
     * at which Bitrix24 downloads it from the connector.
     */
    private const int FILE_TIMEOUT_SECONDS = 300;

    /**
     * Address the business owner is sent to in order to grant access to the account.
     *
     * The permissions come from the login configuration of the Meta application.
     * `prompt=login` makes Meta offer both the Instagram and the Facebook sign-in.
     * The parameters repeat the login address Meta itself shows for the configuration:
     * without `override_default_response_type` the configuration decides the response type.
     */
    public function loginUrl(string $state): string
    {
        return config('connector.instagram.login_url').'?'.http_build_query([
            'client_id' => config('connector.instagram.app_id'),
            'config_id' => config('connector.instagram.config_id'),
            'display' => 'popup',
            'override_default_response_type' => 'true',
            'redirect_uri' => route('instagram.oauth.callback'),
            'response_type' => 'code',
            'prompt' => 'login',
            'state' => $state,
        ]);
    }

    /**
     * Exchange the authorization code for the access token of the client's business.
     *
     * The token has no lifetime unless the login configuration limits it to 60 days.
     *
     * @return array{access_token: string, expires_in: int|null}
     *
     * @throws InstagramApiException
     * @throws ConnectionException
     */
    public function exchangeCode(string $code): array
    {
        $response = $this->guarded('oauth/access_token', fn (): Response => $this->http()->get($this->graphUrl('oauth/access_token'), [
            'client_id' => config('connector.instagram.app_id'),
            'client_secret' => config('connector.instagram.app_secret'),
            'redirect_uri' => route('instagram.oauth.callback'),
            'code' => $code,
        ]));

        $data = $this->decode('oauth/access_token', $response);

        if (empty($data['access_token'])) {
            throw InstagramApiException::fromResponse('oauth/access_token', $response);
        }

        return [
            'access_token' => (string) $data['access_token'],
            'expires_in' => is_numeric($data['expires_in'] ?? null) && (int) $data['expires_in'] > 0
                ? (int) $data['expires_in']
                : null,
        ];
    }

    /**
     * Instagram professional accounts the client shared with the application.
     *
     * @return list<array{id: string, username: string|null}>
     *
     * @throws InstagramApiException
     * @throws ConnectionException
     */
    public function sharedAccounts(string $token): array
    {
        $response = $this->guarded('assigned_instagram_accounts', fn (): Response => $this->http()
            ->withToken($token)
            ->get($this->graphUrl('me/assigned_instagram_accounts'), ['fields' => 'id,username']));

        $accounts = [];

        foreach ((array) ($this->decode('assigned_instagram_accounts', $response)['data'] ?? []) as $account) {
            if (filled($account['id'] ?? null)) {
                $accounts[] = ['id' => (string) $account['id'], 'username' => $account['username'] ?? null];
            }
        }

        return $accounts;
    }

    /**
     * The connected account as Meta shows it now. Succeeds only while the token still
     * gives access to the account.
     *
     * @return array{id: string, username: string|null}
     *
     * @throws InstagramApiException
     * @throws ConnectionException
     */
    public function account(InstagramAccount $account): array
    {
        $response = $this->guarded('account', fn (): Response => $this->http()
            ->withToken((string) $account->access_token)
            ->get($this->graphUrl($account->ig_user_id), ['fields' => 'id,username']));

        $data = $this->decode('account', $response);

        return ['id' => (string) ($data['id'] ?? $account->ig_user_id), 'username' => $data['username'] ?? null];
    }

    /**
     * Ask for one Direct conversation of the account. The answer itself is not used: the
     * call succeeds only while the owner lets connected applications read the messages.
     *
     * @throws InstagramApiException
     * @throws ConnectionException
     */
    public function probeConversations(InstagramAccount $account): void
    {
        $response = $this->guarded('conversations', fn (): Response => $this->http()
            ->withToken((string) $account->access_token)
            ->get($this->graphUrl("{$account->ig_user_id}/conversations"), [
                'platform' => 'instagram',
                'fields' => 'id',
                'limit' => 1,
            ]));

        $this->decode('conversations', $response);
    }

    /**
     * Turn on webhook notifications for an account.
     *
     * @throws InstagramApiException
     * @throws ConnectionException
     */
    public function subscribeToWebhooks(string $igUserId, string $token): void
    {
        $response = $this->guarded('subscribed_apps', fn (): Response => $this->http()
            ->withToken($token)
            ->asForm()
            ->post($this->graphUrl("{$igUserId}/subscribed_apps"), [
                'subscribed_fields' => implode(',', (array) config('connector.instagram.webhook_fields')),
            ]));

        $this->decode('subscribed_apps', $response);
    }

    /**
     * Turn off webhook notifications for an account.
     *
     * @throws InstagramApiException
     * @throws ConnectionException
     */
    public function unsubscribeFromWebhooks(InstagramAccount $account): void
    {
        $response = $this->guarded('subscribed_apps', fn (): Response => $this->http()
            ->withToken((string) $account->access_token)
            ->delete($this->graphUrl("{$account->ig_user_id}/subscribed_apps")));

        $this->decode('subscribed_apps', $response);
    }

    /**
     * Public profile of an Instagram user who wrote to the account.
     *
     * @return array{name: string|null, username: string|null, profile_pic: string|null}
     *
     * @throws InstagramApiException
     * @throws ConnectionException
     */
    public function userProfile(InstagramAccount $account, string $igsid): array
    {
        $response = $this->guarded('user-profile', fn (): Response => $this->http()
            ->withToken((string) $account->access_token)
            ->get($this->graphUrl($igsid), ['fields' => 'name,username,profile_pic']));

        $data = $this->decode('user-profile', $response);

        return [
            'name' => $data['name'] ?? null,
            'username' => $data['username'] ?? null,
            'profile_pic' => $data['profile_pic'] ?? null,
        ];
    }

    /**
     * Send a text message to an Instagram user and return its message id.
     *
     * @throws InstagramApiException
     * @throws ConnectionException
     */
    public function sendText(InstagramAccount $account, string $igsid, string $text, bool $asHumanAgent = false): string
    {
        $body = [
            'recipient' => ['id' => $igsid],
            'message' => ['text' => $text],
        ];

        if ($asHumanAgent) {
            $body['messaging_type'] = 'MESSAGE_TAG';
            $body['tag'] = 'HUMAN_AGENT';
        }

        $response = $this->guarded('messages', fn (): Response => $this->http()
            ->withToken((string) $account->access_token)
            ->asJson()
            ->post($this->graphUrl("{$account->ig_user_id}/messages"), $body));

        $data = $this->decode('messages', $response);

        if (empty($data['message_id'])) {
            throw InstagramApiException::fromResponse('messages', $response);
        }

        return (string) $data['message_id'];
    }

    /**
     * Addresses of the files of a message, signed by Meta anew, in the order the message
     * carries its attachments. Null stands for an attachment Meta shows no file for.
     *
     * @return list<string|null>
     *
     * @throws InstagramApiException
     * @throws ConnectionException
     */
    public function attachmentUrls(InstagramAccount $account, string $messageId): array
    {
        $response = $this->guarded('message', fn (): Response => $this->http()
            ->withToken((string) $account->access_token)
            ->get($this->graphUrl(InstagramMessageId::forGraph($messageId)), ['fields' => 'attachments']));

        $data = $this->decode('message', $response);

        return array_map(
            fn (mixed $attachment): ?string => data_get($attachment, 'image_data.url')
                ?? data_get($attachment, 'video_data.url')
                ?? data_get($attachment, 'file_url'),
            array_values((array) data_get($data, 'attachments.data', [])),
        );
    }

    /**
     * Open a file at an address Meta gave for it. The body is left unread, so the file
     * can be passed on in parts without being held in memory.
     *
     * @throws ConnectionException
     */
    public function openFile(string $url): Response
    {
        return $this->guarded('file', fn (): Response => Http::connectTimeout(5)
            ->timeout(self::FILE_TIMEOUT_SECONDS)
            ->withOptions(['stream' => true])
            ->get($url));
    }

    /**
     * Run a request and keep its address out of a connection error: the code exchange
     * carries the app secret in the query string, and the error text ends up in logs
     * and in failed jobs.
     *
     * @param  Closure(): Response  $request
     *
     * @throws ConnectionException
     */
    private function guarded(string $endpoint, Closure $request): Response
    {
        try {
            return $request();
        } catch (ConnectionException) {
            throw new ConnectionException("Instagram {$endpoint} is unreachable.");
        }
    }

    private function http(): PendingRequest
    {
        return Http::acceptJson()->connectTimeout(5)->timeout(25);
    }

    private function graphUrl(string $path): string
    {
        return rtrim((string) config('connector.instagram.graph_url'), '/')
            .'/'.config('connector.instagram.graph_version')
            .'/'.$path;
    }

    /**
     * @return array<string, mixed>
     *
     * @throws InstagramApiException
     */
    private function decode(string $endpoint, Response $response): array
    {
        if ($response->failed() || $response->json('error') !== null) {
            throw InstagramApiException::fromResponse($endpoint, $response);
        }

        return (array) $response->json();
    }
}
