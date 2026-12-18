<?php

namespace App\Actions\Instagram;

use App\Clients\InstagramClient;
use App\Exceptions\InstagramApiException;
use App\Models\InstagramAccount;
use Illuminate\Http\Client\ConnectionException;

/**
 * Asks Meta whether the token of an account still gives access to it.
 *
 * The token of a business has no refresh call: it works until its lifetime ends or the
 * business removes the application or moves the account. Messages then stop arriving
 * without any error, so the loss is noticed here and shown on the settings page.
 */
class VerifyInstagramAccess
{
    public function __construct(private readonly InstagramClient $instagram) {}

    /**
     * @throws InstagramApiException
     * @throws ConnectionException
     */
    public function handle(InstagramAccount $account): void
    {
        try {
            $profile = $this->instagram->account($account);
        } catch (InstagramApiException $exception) {
            if ($exception->isAccessLost()) {
                $account->markAccessLost();
            }

            throw $exception;
        }

        $account->update([
            'username' => $profile['username'] ?? $account->username,
            'access_lost_at' => null,
        ]);
    }
}
