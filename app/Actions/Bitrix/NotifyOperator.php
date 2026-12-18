<?php

namespace App\Actions\Bitrix;

use App\Clients\BitrixClient;
use App\Exceptions\BitrixApiException;
use App\Models\Portal;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;

/**
 * Tells the operator, right in the open-line chat, why a message did not reach Instagram.
 *
 * Bitrix24 has no "not delivered" status for connectors, so the explanation is posted as a
 * system message. Only a participant of the chat may post into it: the token of the
 * operator who wrote the message is tried first, then the token of the application.
 * A failure to notify is logged and never interrupts message processing.
 */
class NotifyOperator
{
    public function handle(Portal $portal, ?int $chatId, string $text, ?string $operatorAccessToken = null): void
    {
        if ($chatId === null) {
            Log::warning('Operator notice dropped: the chat is unknown.', ['portal' => $portal->id]);

            return;
        }

        $client = BitrixClient::for($portal);
        $lastError = null;

        foreach (filled($operatorAccessToken) ? [$operatorAccessToken, null] : [null] as $accessToken) {
            try {
                $client->addSystemMessage($chatId, $text, $accessToken);

                return;
            } catch (BitrixApiException|ConnectionException $exception) {
                $lastError = $exception->getMessage();
            }
        }

        Log::warning('Operator notice was not delivered.', [
            'portal' => $portal->id,
            'chat' => $chatId,
            'error' => $lastError,
        ]);
    }
}
