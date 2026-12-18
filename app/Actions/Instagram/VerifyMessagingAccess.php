<?php

namespace App\Actions\Instagram;

use App\Clients\InstagramClient;
use App\Exceptions\InstagramApiException;
use App\Models\InstagramAccount;
use Illuminate\Http\Client\ConnectionException;

/**
 * Asks Instagram whether the owner of an account lets connected applications read its
 * Direct messages.
 *
 * The switch lives in the Instagram app and is off by default. The Meta login, the token
 * and the webhook subscription all work without it, but Instagram then delivers no
 * message at all, so the state is noticed here and shown to the person who connects
 * the account.
 */
class VerifyMessagingAccess
{
    public function __construct(private readonly InstagramClient $instagram) {}

    /**
     * @return bool Whether the application may read the messages of the account.
     *
     * @throws InstagramApiException When Instagram refused the check for another reason; what is known about the account stays as it was.
     * @throws ConnectionException
     */
    public function handle(InstagramAccount $account): bool
    {
        try {
            $this->instagram->probeConversations($account);
        } catch (InstagramApiException $exception) {
            if (! $exception->isMessagingDisabled()) {
                throw $exception;
            }

            $account->markMessagingDisabled();

            return false;
        }

        $account->update(['messaging_disabled_at' => null]);

        return true;
    }
}
