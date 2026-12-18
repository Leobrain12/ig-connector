<?php

namespace App\Http\Controllers\Bitrix;

use App\Actions\Bitrix\VerifyBitrixEvent;
use App\Enums\WebhookProvider;
use App\Http\Controllers\Controller;
use App\Jobs\ProcessBitrixEventJob;
use App\Models\WebhookEvent;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class EventController extends Controller
{
    /**
     * Receives portal events: operator messages, connector and line removal, uninstallation.
     *
     * The event is verified, written to the journal without secrets and processed in the
     * queue, so Bitrix24 gets its answer immediately.
     */
    public function __invoke(Request $request, VerifyBitrixEvent $verifyEvent): Response
    {
        $payload = $request->all();
        $portal = $verifyEvent->handle($payload);

        abort_if($portal === null, 403, 'The event is not signed by a known portal.');

        $event = WebhookEvent::record(
            WebhookProvider::Bitrix,
            strtoupper((string) $request->input('event')),
            $payload,
        );

        $accessToken = $request->input('auth.access_token');

        ProcessBitrixEventJob::dispatch($event->id, $portal->id, is_string($accessToken) ? $accessToken : null);

        return response('OK');
    }
}
