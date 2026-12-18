<?php

namespace App\Http\Controllers\Instagram;

use App\Enums\WebhookProvider;
use App\Http\Controllers\Controller;
use App\Jobs\ProcessInstagramWebhookJob;
use App\Models\WebhookEvent;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class WebhookController extends Controller
{
    /**
     * Subscription check Meta performs when the webhook address is saved in the app dashboard.
     */
    public function verify(Request $request): Response
    {
        $verifyToken = (string) config('connector.instagram.verify_token');

        abort_unless(
            $request->query('hub_mode') === 'subscribe'
                && $verifyToken !== ''
                && is_string($request->query('hub_verify_token'))
                && hash_equals($verifyToken, $request->query('hub_verify_token')),
            403,
        );

        return response((string) $request->query('hub_challenge'))->header('Content-Type', 'text/plain');
    }

    /**
     * Receives Meta notifications. Only requests signed with the app secret are accepted;
     * the notification is stored and processed in the queue so Meta is answered at once.
     */
    public function receive(Request $request): Response
    {
        abort_unless($this->hasValidSignature($request), 403, 'Invalid signature.');

        $payload = (array) json_decode($request->getContent(), true);

        if (($payload['object'] ?? null) === 'instagram') {
            $event = WebhookEvent::record(WebhookProvider::Instagram, 'instagram', $payload);

            ProcessInstagramWebhookJob::dispatch($event->id);
        }

        return response('EVENT_RECEIVED');
    }

    private function hasValidSignature(Request $request): bool
    {
        $secret = (string) config('connector.instagram.app_secret');
        $signature = $request->header('X-Hub-Signature-256');

        if ($secret === '' || ! is_string($signature)) {
            return false;
        }

        return hash_equals('sha256='.hash_hmac('sha256', $request->getContent(), $secret), $signature);
    }
}
