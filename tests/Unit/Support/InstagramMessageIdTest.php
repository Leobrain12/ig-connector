<?php

use App\Support\InstagramMessageId;

it('takes the id the Send API returned and the id of the echo for one message', function () {
    expect(InstagramMessageId::same(instagramGraphMessageId(), instagramWebhookMessageId()))->toBeTrue();
});

it('tells two messages of one dialog apart', function () {
    $nextMessageOfTheDialog = 'aWdfZAG1faXRlbToxOklHTWVzc2FnZAUlEOjE3ODQxNDAwMDAwMDAwMDAxOjM0MDI4MjM2Njg0MTcxMDMwMDAwMDAwMDAwMDAwMDAwMDAwMDAwMTozMzE2MDM3MDE0NjUyODc3MjM2Njc1NzM2MzEwMTcyMDAwMgZDZD';

    expect(InstagramMessageId::same(instagramGraphMessageId(), $nextMessageOfTheDialog))->toBeFalse();
});

it('compares ids that are not a packed name as they are', function (string $first, string $second, bool $same) {
    expect(InstagramMessageId::same($first, $second))->toBe($same);
})->with([
    'equal ids' => ['mid.operator.1', 'mid.operator.1', true],
    'different ids' => ['mid.operator.1', 'mid.operator.2', false],
    'a start that only looks like the mark of a sent message' => ['new_mid.operator.1', 'mid.operator.1', false],
]);

it('turns the id a webhook gave into the id the Graph API shows the message under', function () {
    expect(InstagramMessageId::forGraph(instagramWebhookMessageId()))->toBe(instagramGraphMessageId());
});

it('leaves an id the Graph API already knows, or one that is not a packed name, as it is', function (string $messageId) {
    expect(InstagramMessageId::forGraph($messageId))->toBe($messageId);
})->with([
    'an id of the Graph API' => [fn () => instagramGraphMessageId()],
    'an id that is not a packed name' => ['mid.operator.1'],
]);
