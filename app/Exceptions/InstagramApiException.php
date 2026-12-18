<?php

namespace App\Exceptions;

use Illuminate\Http\Client\Response;
use RuntimeException;

class InstagramApiException extends RuntimeException
{
    /**
     * Error subcodes Meta is known to return for a message sent outside the allowed window.
     * The documentation does not list them, so the message text is matched as well.
     *
     * @var list<int>
     */
    private const array WINDOW_SUBCODES = [2534022, 2018278, 2018001];

    /**
     * Graph API codes of a refused permission: "(#10) Access is denied because the instagram
     * account type is not business or creator", "(#200) Permissions error".
     *
     * @var list<int>
     */
    private const array PERMISSION_CODES = [10, 200];

    public function __construct(
        public readonly string $endpoint,
        public readonly string $description,
        public readonly ?int $errorCode,
        public readonly ?int $errorSubcode,
        public readonly int $status,
    ) {
        parent::__construct("Instagram {$endpoint} failed: {$description}");
    }

    public static function fromResponse(string $endpoint, Response $response): self
    {
        $code = $response->json('error.code');
        $subcode = $response->json('error.error_subcode');

        return new self(
            $endpoint,
            (string) ($response->json('error.message') ?? 'HTTP '.$response->status()),
            is_numeric($code) ? (int) $code : null,
            is_numeric($subcode) ? (int) $subcode : null,
            $response->status(),
        );
    }

    /**
     * Whether Instagram refused the message because the messaging window is closed.
     */
    public function isOutsideWindow(): bool
    {
        return in_array($this->errorSubcode, self::WINDOW_SUBCODES, true)
            || preg_match('/outside (of )?(the )?allowed window/i', $this->description) === 1;
    }

    /**
     * Whether the account access token is expired or revoked.
     */
    public function isTokenInvalid(): bool
    {
        return $this->errorCode === 190;
    }

    /**
     * Whether Meta no longer lets the application work with the account: the token is
     * expired or revoked, or the business took the account or the permission away.
     */
    public function isAccessLost(): bool
    {
        return $this->isTokenInvalid()
            || (in_array($this->errorCode, self::PERMISSION_CODES, true)
                && ! $this->isOutsideWindow()
                && ! $this->isMessagingDisabled());
    }

    /**
     * Whether the owner of the account keeps Direct messages closed to connected applications:
     * "(#200) The account owner has disabled access to Instagram Direct Messaging Outside of
     * Instagram App". The code is the one of any refused permission, so the text is matched.
     * The token itself is fine, and the owner opens the messages in the Instagram app.
     */
    public function isMessagingDisabled(): bool
    {
        return $this->errorCode === 200
            && preg_match('/disabled access to Instagram Direct Messaging/i', $this->description) === 1;
    }

    /**
     * Whether repeating the same request later may succeed.
     */
    public function isTransient(): bool
    {
        return $this->status >= 500;
    }
}
