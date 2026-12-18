<?php

namespace App\Jobs;

use App\Actions\Instagram\PushFilesToBitrixAgain;
use App\Models\Message;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Hands the files Bitrix24 did not take with a message over again, after a pause.
 *
 * Bitrix24 waits for a file only a few seconds and gives it up when the connector or Meta
 * answered slower than that. The pause lets the cause pass.
 */
class PushFilesToBitrixAgainJob implements ShouldQueue
{
    use Queueable;

    /**
     * Pauses before the first and before the second repeated hand-over, in seconds.
     * Every failed one leaves a "file not received" notice in the chat, so there are only two.
     */
    private const array PAUSES = [30, 180];

    public int $tries = 3;

    /**
     * @param  list<int>  $positions  Positions of the files among the attachments of the message.
     * @param  int  $attempt  Number of the repeated hand-over, starting from one.
     */
    public function __construct(
        public readonly string $messageId,
        public readonly array $positions,
        public readonly int $attempt,
    ) {}

    /**
     * Plans the repeated hand-over with the given number. After the last one the files
     * stay missing in the chat.
     *
     * @param  list<int>  $positions  Positions of the files Bitrix24 did not take.
     */
    public static function plan(Message $message, array $positions, int $attempt): void
    {
        if ($positions === []) {
            return;
        }

        if (! isset(self::PAUSES[$attempt - 1])) {
            Log::warning('Bitrix24 did not take files of an Instagram message.', [
                'message' => $message->id,
                'positions' => $positions,
            ]);

            return;
        }

        self::dispatch($message->id, $positions, $attempt)->delay(self::PAUSES[$attempt - 1]);
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [10, 60];
    }

    public function handle(PushFilesToBitrixAgain $pushFilesAgain): void
    {
        $message = Message::query()->find($this->messageId);

        if ($message === null || ! $message->conversation->account->is_active) {
            return;
        }

        self::plan(
            $message,
            $pushFilesAgain->handle($message, $this->positions, $this->attempt),
            $this->attempt + 1,
        );
    }
}
