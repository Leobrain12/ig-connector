<?php

namespace App\Clients;

use App\Actions\Bitrix\RefreshBitrixToken;
use App\Exceptions\BitrixApiException;
use App\Models\Portal;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * REST client of one Bitrix24 portal.
 *
 * Calls are made with the portal's application token, refreshed when it expires.
 * A call can instead be made with a token of a specific user (the one a placement
 * or an event came with); such a token is used as is and never refreshed.
 */
class BitrixClient
{
    /**
     * Errors Bitrix24 answers with when the access token is no longer valid.
     *
     * @var list<string>
     */
    private const array EXPIRED_TOKEN_ERRORS = ['expired_token', 'invalid_token', 'NO_AUTH_FOUND'];

    public function __construct(
        private Portal $portal,
        private readonly RefreshBitrixToken $refreshToken,
    ) {}

    public static function for(Portal $portal): self
    {
        return app()->make(self::class, ['portal' => $portal]);
    }

    /**
     * Call a REST method and return the decoded response.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     *
     * @throws BitrixApiException
     */
    public function call(string $method, array $params = [], ?string $userAccessToken = null): array
    {
        if ($userAccessToken !== null) {
            return $this->decode($method, $this->send($method, $params, $userAccessToken));
        }

        if ($this->portal->accessTokenExpired()) {
            $this->portal = $this->refreshToken->handle($this->portal);
        }

        $response = $this->send($method, $params, (string) $this->portal->accessToken());

        if ($this->tokenRejected($response)) {
            $this->portal = $this->refreshToken->handle($this->portal);
            $response = $this->send($method, $params, (string) $this->portal->accessToken());
        }

        return $this->decode($method, $response);
    }

    /**
     * Register (or update) the open-line connector of this application in the portal.
     *
     * @param  array<string, mixed>  $definition
     */
    public function registerConnector(array $definition): void
    {
        $this->call('imconnector.register', $definition);
    }

    /**
     * Subscribe a handler to a portal event; an existing subscription is not an error.
     */
    public function bindEvent(string $event, string $handler): void
    {
        try {
            $this->call('event.bind', ['event' => $event, 'handler' => $handler]);
        } catch (BitrixApiException $exception) {
            if (! str_contains(strtolower($exception->description), 'already')) {
                throw $exception;
            }
        }
    }

    public function activateConnector(int $lineId, bool $active): void
    {
        $this->call('imconnector.activate', [
            'CONNECTOR' => $this->connectorId(),
            'LINE' => $lineId,
            'ACTIVE' => $active ? 1 : 0,
        ]);
    }

    /**
     * Describe the connected channel on the open-line settings page.
     *
     * @param  array{id: string, url: string|null, url_im: string|null, name: string}  $data
     */
    public function setConnectorData(int $lineId, array $data): void
    {
        $this->call('imconnector.connector.data.set', [
            'CONNECTOR' => $this->connectorId(),
            'LINE' => $lineId,
            'DATA' => $data,
        ]);
    }

    /**
     * Put messages of the external channel into the open line.
     *
     * @param  list<array<string, mixed>>  $messages
     * @return list<array<string, mixed>> Per-message results in the order the messages were sent.
     */
    public function sendMessages(int $lineId, array $messages): array
    {
        $response = $this->call('imconnector.send.messages', [
            'CONNECTOR' => $this->connectorId(),
            'LINE' => $lineId,
            'MESSAGES' => $messages,
        ]);

        return array_values((array) data_get($response, 'result.DATA.RESULT', []));
    }

    /**
     * Tell the open line that an operator message reached the external channel.
     *
     * @param  list<string>  $externalMessageIds
     */
    public function confirmDelivery(
        int $lineId,
        int $chatId,
        int $messageId,
        string $externalChatId,
        array $externalMessageIds,
    ): void {
        $this->call('imconnector.send.status.delivery', [
            'CONNECTOR' => $this->connectorId(),
            'LINE' => $lineId,
            'MESSAGES' => [[
                'im' => ['chat_id' => $chatId, 'message_id' => $messageId],
                'message' => ['id' => $externalMessageIds],
                'chat' => ['id' => $externalChatId],
            ]],
        ]);
    }

    /**
     * Post a system message into a chat; only a user who can write to the chat may do it.
     */
    public function addSystemMessage(int $chatId, string $text, ?string $userAccessToken = null): void
    {
        $this->call('im.message.add', [
            'DIALOG_ID' => 'chat'.$chatId,
            'MESSAGE' => $text,
            'SYSTEM' => 'Y',
            'URL_PREVIEW' => 'N',
        ], $userAccessToken);
    }

    /**
     * Profile of the user a token belongs to.
     *
     * @return array<string, mixed>
     */
    public function profile(string $userAccessToken): array
    {
        return (array) data_get($this->call('profile', [], $userAccessToken), 'result', []);
    }

    /**
     * Description of the application a token was issued for.
     *
     * @return array<string, mixed>
     */
    public function appInfo(string $userAccessToken): array
    {
        return (array) data_get($this->call('app.info', [], $userAccessToken), 'result', []);
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function send(string $method, array $params, string $accessToken): Response
    {
        return Http::asJson()
            ->acceptJson()
            ->connectTimeout(5)
            ->timeout(25)
            ->post("https://{$this->portal->domain}/rest/{$method}.json", [...$params, 'auth' => $accessToken]);
    }

    private function tokenRejected(Response $response): bool
    {
        return $response->status() === 401
            && in_array($response->json('error'), self::EXPIRED_TOKEN_ERRORS, true);
    }

    /**
     * @return array<string, mixed>
     *
     * @throws BitrixApiException
     */
    private function decode(string $method, Response $response): array
    {
        if ($response->failed() || $response->json('error') !== null) {
            throw BitrixApiException::fromResponse($method, $response);
        }

        return (array) $response->json();
    }

    private function connectorId(): string
    {
        return (string) config('connector.bitrix.connector.id');
    }
}
