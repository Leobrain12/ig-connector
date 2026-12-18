<?php

namespace App\Jobs;

use App\Actions\Instagram\DisconnectInstagramAccount;
use App\Actions\Instagram\SendOperatorReply;
use App\Models\InstagramAccount;
use App\Models\Portal;
use App\Models\WebhookEvent;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Processes one verified Bitrix24 event.
 *
 * The job is encrypted in the queue because it carries the access token of the operator
 * who caused the event; the token is deliberately kept out of the webhook journal.
 */
class ProcessBitrixEventJob implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public function __construct(
        public readonly string $webhookEventId,
        public readonly string $portalId,
        public readonly ?string $operatorAccessToken = null,
    ) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [10, 60, 300, 900];
    }

    public function handle(SendOperatorReply $sendOperatorReply, DisconnectInstagramAccount $disconnect): void
    {
        $event = WebhookEvent::query()->findOrFail($this->webhookEventId);
        $portal = Portal::query()->findOrFail($this->portalId);
        $data = data_get($event->payload, 'data');

        match ($event->event) {
            'ONIMCONNECTORMESSAGEADD' => $this->sendOperatorReplies($sendOperatorReply, $portal, (array) $data),
            'ONIMCONNECTORSTATUSDELETE', 'ONIMCONNECTORLINEDELETE' => $this->disconnectLine($disconnect, $portal, $data),
            'ONAPPUNINSTALL' => $this->uninstall($disconnect, $portal),
            default => null,
        };

        $event->markProcessed();
    }

    public function failed(Throwable $exception): void
    {
        WebhookEvent::query()->find($this->webhookEventId)?->markFailed($exception);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function sendOperatorReplies(SendOperatorReply $sendOperatorReply, Portal $portal, array $data): void
    {
        if (! $this->isOurConnector($data) || ! is_numeric(data_get($data, 'LINE'))) {
            return;
        }

        foreach ((array) data_get($data, 'MESSAGES', []) as $item) {
            if (is_array($item)) {
                $sendOperatorReply->handle($portal, (int) data_get($data, 'LINE'), $item, $this->operatorAccessToken);
            }
        }
    }

    /**
     * The connector was switched off on a line, or the line itself was deleted.
     */
    private function disconnectLine(DisconnectInstagramAccount $disconnect, Portal $portal, mixed $data): void
    {
        if (is_array($data) && ! $this->isOurConnector($data)) {
            return;
        }

        $lineId = is_array($data)
            ? (data_get($data, 'line') ?? data_get($data, 'LINE') ?? data_get($data, 'line_id') ?? data_get($data, 'ID'))
            : $data;

        if (! is_numeric($lineId)) {
            return;
        }

        $portal->instagramAccounts()
            ->active()
            ->where('line_id', (int) $lineId)
            ->get()
            ->each(fn (InstagramAccount $account) => $disconnect->handle($account, unsubscribe: true));
    }

    private function uninstall(DisconnectInstagramAccount $disconnect, Portal $portal): void
    {
        $portal->instagramAccounts()
            ->active()
            ->get()
            ->each(fn (InstagramAccount $account) => $disconnect->handle($account, unsubscribe: true));

        $portal->update(['is_active' => false]);
    }

    /**
     * Events of other connectors of the portal can reach the same handler.
     *
     * @param  array<string, mixed>  $data
     */
    private function isOurConnector(array $data): bool
    {
        $connector = data_get($data, 'CONNECTOR') ?? data_get($data, 'connector');

        return $connector === null || $connector === config('connector.bitrix.connector.id');
    }
}
