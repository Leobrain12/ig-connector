<?php

namespace App\Actions\Instagram;

use App\Clients\InstagramClient;
use App\Exceptions\InstagramApiException;
use App\Models\Conversation;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;

/**
 * Keeps the name and the avatar of the customer up to date.
 *
 * The profile is optional decoration: when Instagram refuses to show it, the dialog
 * goes on without a name.
 */
class SyncConversationProfile
{
    private const int REFRESH_AFTER_DAYS = 7;

    public function __construct(private readonly InstagramClient $instagram) {}

    public function handle(Conversation $conversation): void
    {
        if ($conversation->profile_synced_at?->greaterThan(now()->subDays(self::REFRESH_AFTER_DAYS))) {
            return;
        }

        try {
            $profile = $this->instagram->userProfile($conversation->account, $conversation->igsid);
        } catch (InstagramApiException|ConnectionException $exception) {
            Log::info('Instagram profile was not loaded.', [
                'conversation' => $conversation->id,
                'error' => $exception->getMessage(),
            ]);

            return;
        }

        $conversation->update([
            'name' => $profile['name'],
            'username' => $profile['username'],
            'avatar_url' => $profile['profile_pic'],
            'profile_synced_at' => now(),
        ]);
    }
}
