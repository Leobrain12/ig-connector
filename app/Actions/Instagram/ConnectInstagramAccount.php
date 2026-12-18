<?php

namespace App\Actions\Instagram;

use App\Clients\BitrixClient;
use App\Clients\InstagramClient;
use App\Exceptions\BitrixApiException;
use App\Exceptions\InstagramAccountChoiceException;
use App\Exceptions\InstagramApiException;
use App\Models\InstagramAccount;
use App\Models\Portal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Finishes the Meta login: stores the account, turns on its webhooks and
 * activates the connector on the open line.
 */
class ConnectInstagramAccount
{
    public function __construct(
        private readonly InstagramClient $instagram,
        private readonly DisconnectInstagramAccount $disconnect,
        private readonly VerifyMessagingAccess $verifyMessagingAccess,
    ) {}

    /**
     * @throws InstagramAccountChoiceException
     * @throws InstagramApiException
     * @throws BitrixApiException
     * @throws ConnectionException
     */
    public function handle(Portal $portal, int $lineId, ?int $echoUserId, string $code): InstagramAccount
    {
        $token = $this->instagram->exchangeCode($code);
        $profile = $this->chooseAccount($portal, $lineId, $this->instagram->sharedAccounts($token['access_token']));

        $this->instagram->subscribeToWebhooks($profile['id'], $token['access_token']);

        $this->releaseLine($portal, $lineId, $profile['id']);
        $this->releaseAccount($portal, $lineId, $profile['id']);

        $account = InstagramAccount::updateOrCreate(['ig_user_id' => $profile['id']], [
            'portal_id' => $portal->id,
            'username' => $profile['username'],
            'access_token' => $token['access_token'],
            'token_expires_at' => $token['expires_in'] === null ? null : now()->addSeconds($token['expires_in']),
            'access_lost_at' => null,
            'line_id' => $lineId,
            'echo_user_id' => $echoUserId,
            'is_active' => true,
        ]);

        try {
            $client = BitrixClient::for($portal);
            $client->activateConnector($lineId, true);
            $client->setConnectorData($lineId, [
                'id' => $account->ig_user_id,
                'url' => $account->profileUrl(),
                'url_im' => $account->username ? "https://ig.me/m/{$account->username}" : null,
                'name' => $account->username ? '@'.$account->username : $account->ig_user_id,
            ]);
        } catch (Throwable $exception) {
            $account->deactivate();

            throw $exception;
        }

        $this->checkMessagingAccess($account);

        return $account;
    }

    /**
     * The login succeeds even when the owner keeps Direct messages closed to connected
     * applications. The check only feeds the warning for the person who connects the
     * account, so its own failure does not undo the connection.
     */
    private function checkMessagingAccess(InstagramAccount $account): void
    {
        try {
            $this->verifyMessagingAccess->handle($account);
        } catch (InstagramApiException|ConnectionException $exception) {
            Log::info('Messaging access of a connected Instagram account was not checked.', [
                'account' => $account->id,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * One login can share several accounts of a business, while an open line serves one.
     * Accounts that already serve another line stay where they are, so a business connects
     * its accounts one by one and a later login does not take the earlier ones away.
     *
     * @param  list<array{id: string, username: string|null}>  $shared
     * @return array{id: string, username: string|null}
     *
     * @throws InstagramAccountChoiceException
     */
    private function chooseAccount(Portal $portal, int $lineId, array $shared): array
    {
        if ($shared === []) {
            throw InstagramAccountChoiceException::nothingShared();
        }

        if (count($shared) === 1) {
            return $shared[0];
        }

        $servingAnotherLine = InstagramAccount::query()
            ->active()
            ->whereIn('ig_user_id', array_column($shared, 'id'))
            ->where(fn (Builder $query) => $query
                ->where('portal_id', '!=', $portal->id)
                ->orWhere('line_id', '!=', $lineId))
            ->pluck('ig_user_id')
            ->all();

        $free = array_values(array_filter(
            $shared,
            fn (array $account): bool => ! in_array($account['id'], $servingAnotherLine, true),
        ));

        if (count($free) !== 1) {
            throw InstagramAccountChoiceException::severalShared($free === [] ? $shared : $free);
        }

        return $free[0];
    }

    /**
     * An open line serves one Instagram account: the previous one is disconnected.
     */
    private function releaseLine(Portal $portal, int $lineId, string $igUserId): void
    {
        $portal->instagramAccounts()
            ->where('line_id', $lineId)
            ->where('ig_user_id', '!=', $igUserId)
            ->get()
            ->each(fn (InstagramAccount $account) => $this->disconnect->handle($account, unsubscribe: true));
    }

    /**
     * An Instagram account serves one open line: it is taken off the line it was on before.
     */
    private function releaseAccount(Portal $portal, int $lineId, string $igUserId): void
    {
        $account = InstagramAccount::query()->active()->where('ig_user_id', $igUserId)->first();

        if ($account === null || ($account->portal_id === $portal->id && $account->line_id === $lineId)) {
            return;
        }

        $this->disconnect->handle($account, deactivateLine: true);
    }
}
