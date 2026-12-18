<?php

namespace App\Console\Commands;

use App\Actions\Instagram\VerifyInstagramAccess;
use App\Actions\Instagram\VerifyMessagingAccess;
use App\Exceptions\InstagramApiException;
use App\Models\InstagramAccount;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;

#[Signature('instagram:check-access')]
#[Description('Check that Meta still gives access to the connected Instagram accounts and their messages')]
class CheckInstagramAccess extends Command
{
    public function handle(VerifyInstagramAccess $verifyAccess, VerifyMessagingAccess $verifyMessagingAccess): int
    {
        $failed = 0;

        InstagramAccount::query()
            ->active()
            ->whereNotNull('access_token')
            ->each(function (InstagramAccount $account) use ($verifyAccess, $verifyMessagingAccess, &$failed): void {
                try {
                    $verifyAccess->handle($account);
                    $messagesAreOpen = $verifyMessagingAccess->handle($account);
                } catch (InstagramApiException|ConnectionException $exception) {
                    $failed++;
                    $this->error("Access to account {$account->id} was not confirmed: {$exception->getMessage()}");
                    Log::warning('Access to an Instagram account was not confirmed.', [
                        'account' => $account->id,
                        'access_lost' => $account->access_lost_at !== null,
                        'error' => $exception->getMessage(),
                    ]);

                    return;
                }

                if (! $messagesAreOpen) {
                    $failed++;
                    $this->error("Account {$account->id} keeps its messages closed to connected applications.");
                    Log::warning('An Instagram account keeps its messages closed to connected applications.', [
                        'account' => $account->id,
                    ]);
                }
            });

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
