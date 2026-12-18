<?php

namespace App\Jobs;

use App\Actions\Instagram\ReceiveCustomerMessage;
use App\Actions\Instagram\ReceiveEchoMessage;
use App\Models\InstagramAccount;
use App\Models\WebhookEvent;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Processes one stored Meta notification: customer messages and echoes of business messages.
 */
class ProcessInstagramWebhookJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public function __construct(public readonly string $webhookEventId) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [10, 60, 300, 900];
    }

    public function handle(ReceiveCustomerMessage $receiveCustomerMessage, ReceiveEchoMessage $receiveEchoMessage): void
    {
        $event = WebhookEvent::query()->findOrFail($this->webhookEventId);

        foreach ((array) data_get($event->payload, 'entry', []) as $entry) {
            $account = InstagramAccount::forWebhookEntry((string) data_get($entry, 'id'));

            if ($account === null) {
                continue;
            }

            foreach ((array) data_get($entry, 'messaging', []) as $messaging) {
                if (! is_array(data_get($messaging, 'message'))) {
                    continue;
                }

                data_get($messaging, 'message.is_echo')
                    ? $receiveEchoMessage->handle($account, $messaging)
                    : $receiveCustomerMessage->handle($account, $messaging);
            }
        }

        $event->markProcessed();
    }

    public function failed(Throwable $exception): void
    {
        WebhookEvent::query()->find($this->webhookEventId)?->markFailed($exception);
    }
}
