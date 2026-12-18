<?php

use App\Actions\Instagram\PushFilesToBitrixAgain;
use App\Jobs\PushFilesToBitrixAgainJob;
use App\Models\Conversation;
use App\Models\InstagramAccount;
use App\Models\Message;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/**
 * Runs the job the way a queue worker does, without putting it into a queue first.
 *
 * @param  list<int>  $positions
 */
function pushFilesToBitrixAgain(string $messageId, array $positions, int $attempt): void
{
    (new PushFilesToBitrixAgainJob($messageId, $positions, $attempt))->handle(app(PushFilesToBitrixAgain::class));
}

it('plans the second repeated hand-over three minutes after a first one Bitrix24 did not take', function () {
    Queue::fake([PushFilesToBitrixAgainJob::class]);
    $message = Message::factory()->withImage('https://cdn.example.test/photo')->create();
    Http::fake([
        bitrixRestUrl($message->conversation->account->portal, 'imconnector.send.messages') => Http::response(bitrixMessageAccepted(4021, [])),
    ]);

    pushFilesToBitrixAgain($message->id, [0], 1);

    Http::assertSentCount(1);
    Queue::assertPushed(fn (PushFilesToBitrixAgainJob $job) => $job->messageId === $message->id
        && $job->positions === [0]
        && $job->attempt === 2
        && $job->delay === 180);
});

it('plans nothing more once Bitrix24 took the file', function () {
    Queue::fake([PushFilesToBitrixAgainJob::class]);
    $message = Message::factory()->withImage('https://cdn.example.test/photo')->create();
    Http::fake([
        bitrixRestUrl($message->conversation->account->portal, 'imconnector.send.messages') => Http::response(bitrixMessageAccepted(4021, [501])),
    ]);

    pushFilesToBitrixAgain($message->id, [0], 1);

    Http::assertSentCount(1);
    Queue::assertNothingPushed();
});

it('hands nothing over when there is no longer a file to hand over to an open line', function (Closure $job) {
    Queue::fake([PushFilesToBitrixAgainJob::class]);
    Http::fake();

    pushFilesToBitrixAgain(...$job());

    Http::assertNothingSent();
    Queue::assertNothingPushed();
})->with([
    'the message is gone' => [fn (): array => ['01a28aed-0000-7000-8000-000000000000', [0], 1]],
    'the account was disconnected from its open line' => [fn (): array => [
        Message::factory()
            ->for(Conversation::factory()->for(InstagramAccount::factory()->disconnected(), 'account'))
            ->withImage('https://cdn.example.test/photo')
            ->create()
            ->id,
        [0],
        1,
    ]],
    'the message has no file at that position' => [fn (): array => [
        Message::factory()->withImage('https://cdn.example.test/photo')->create()->id,
        [1],
        1,
    ]],
]);
