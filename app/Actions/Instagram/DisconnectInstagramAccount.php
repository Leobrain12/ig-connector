<?php

namespace App\Actions\Instagram;

use App\Clients\BitrixClient;
use App\Clients\InstagramClient;
use App\Exceptions\BitrixApiException;
use App\Exceptions\InstagramApiException;
use App\Models\InstagramAccount;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;

/**
 * Stops serving an Instagram account.
 *
 * The dialogs stay in the database, so reconnecting the same account continues them.
 * Calls to Meta and Bitrix24 are best effort: the account is deactivated even when the
 * other side is unreachable or has already forgotten it.
 */
class DisconnectInstagramAccount
{
    public function __construct(private readonly InstagramClient $instagram) {}

    /**
     * @param  bool  $unsubscribe  Turn off Meta webhooks for the account.
     * @param  bool  $deactivateLine  Switch the connector off on the open line in Bitrix24.
     */
    public function handle(InstagramAccount $account, bool $unsubscribe = false, bool $deactivateLine = false): void
    {
        if ($unsubscribe && filled($account->access_token)) {
            try {
                $this->instagram->unsubscribeFromWebhooks($account);
            } catch (InstagramApiException|ConnectionException $exception) {
                Log::info('Instagram webhooks were not unsubscribed.', [
                    'account' => $account->id,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        if ($deactivateLine && $account->line_id !== null && $account->portal?->is_active) {
            try {
                BitrixClient::for($account->portal)->activateConnector($account->line_id, false);
            } catch (BitrixApiException|ConnectionException $exception) {
                Log::info('Bitrix24 connector was not deactivated.', [
                    'account' => $account->id,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        $account->deactivate();
    }
}
