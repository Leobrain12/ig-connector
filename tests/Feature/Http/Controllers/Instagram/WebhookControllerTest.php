<?php

use App\Enums\MessageDirection;
use App\Enums\MessageSource;
use App\Enums\MessageStatus;
use App\Enums\WebhookStatus;
use App\Jobs\PushFilesToBitrixAgainJob;
use App\Models\Conversation;
use App\Models\InstagramAccount;
use App\Models\Message;
use App\Models\WebhookEvent;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/**
 * A connected account with the id Meta puts into `entry.id`, serving open line 3.
 */
function connectedAccount(array $attributes = []): InstagramAccount
{
    return InstagramAccount::factory()->create([
        'ig_user_id' => '17841400000000001',
        'line_id' => 3,
        'echo_user_id' => 42,
        ...$attributes,
    ]);
}

/**
 * A message the Instagram user 5550001 sent on 2026-12-13 at 11:55:00 UTC.
 *
 * @param  array<string, mixed>  $message
 * @return array<string, mixed>
 */
function customerMessaging(array $message = []): array
{
    return [
        'sender' => ['id' => '5550001'],
        'recipient' => ['id' => '17841400000000001'],
        'timestamp' => 1797162900000,
        'message' => ['mid' => 'mid.customer.1', 'text' => 'Здравствуйте', ...$message],
    ];
}

/**
 * An echo of a message the business sent to the Instagram user 5550001.
 *
 * @return array<string, mixed>
 */
function echoMessaging(string $mid, string $text): array
{
    return [
        'sender' => ['id' => '17841400000000001'],
        'recipient' => ['id' => '5550001'],
        'timestamp' => 1797163140000,
        'message' => ['mid' => $mid, 'text' => $text, 'is_echo' => true],
    ];
}

describe('verify', function () {
    it('answers the subscription check with the challenge', function () {
        $response = $this->get(route('instagram.webhook.verify', [
            'hub.mode' => 'subscribe',
            'hub.verify_token' => 'instagram-verify-token',
            'hub.challenge' => '1158201444',
        ]));

        $response->assertOk()->assertContent('1158201444');
    });

    it('returns 403 for a wrong verify token', function () {
        $response = $this->get(route('instagram.webhook.verify', [
            'hub.mode' => 'subscribe',
            'hub.verify_token' => 'guessed-token',
            'hub.challenge' => '1158201444',
        ]));

        $response->assertForbidden();
    });
});

describe('receive', function () {
    it('returns 403 and stores nothing when the signature is not valid', function (string|false $signature) {
        connectedAccount();
        Http::fake();

        $response = postInstagramNotification(instagramNotification('17841400000000001', customerMessaging()), $signature);

        $response->assertForbidden();
        expect(WebhookEvent::count())->toBe(0)->and(Message::count())->toBe(0);
        Http::assertNothingSent();
    })->with([
        'signed with another secret' => 'sha256=0000000000000000000000000000000000000000000000000000000000000000',
        'not signed' => false,
    ]);

    it('puts a customer message into the open line with the profile of the customer', function () {
        $account = connectedAccount();
        Http::fake([
            'graph.facebook.com/v27.0/5550001?*' => Http::response([
                'name' => 'Анна 🌸 Иванова',
                'username' => 'anna.iv',
                'profile_pic' => 'https://cdn.example.test/anna.jpg',
            ]),
            bitrixRestUrl($account->portal, 'imconnector.send.messages') => Http::response(bitrixMessageAccepted(4021)),
        ]);

        $response = postInstagramNotification(instagramNotification('17841400000000001', customerMessaging()));

        $response->assertOk()->assertContent('EVENT_RECEIVED');

        $conversation = Conversation::sole();
        expect($conversation)
            ->instagram_account_id->toBe($account->id)
            ->igsid->toBe('5550001')
            ->name->toBe('Анна 🌸 Иванова')
            ->username->toBe('anna.iv')
            ->bitrix_chat_id->toBe(4021)
            ->last_customer_activity_at->toDateTimeString()->toBe('2026-12-13 11:55:00');
        expect(Message::sole())
            ->conversation_id->toBe($conversation->id)
            ->mid->toBe('mid.customer.1')
            ->direction->toBe(MessageDirection::Inbound)
            ->source->toBe(MessageSource::Customer)
            ->text->toBe('Здравствуйте')
            ->status->toBe(MessageStatus::Delivered);
        expect(WebhookEvent::sole()->status)->toBe(WebhookStatus::Processed);

        Http::assertSent(fn (Request $request) => $request->url() === 'https://graph.facebook.com/v27.0/5550001?fields=name%2Cusername%2Cprofile_pic'
            && $request->hasHeader('Authorization', 'Bearer instagram-access-token'));
        Http::assertSent(fn (Request $request) => $request->url() === bitrixRestUrl($account->portal, 'imconnector.send.messages')
            && $request['CONNECTOR'] === 'igc_direct'
            && $request['LINE'] === 3
            && $request['MESSAGES'] === [[
                'user' => [
                    'id' => '5550001',
                    'name' => 'Анна Иванова',
                    'picture' => ['url' => 'https://cdn.example.test/anna.jpg'],
                    'url' => 'https://www.instagram.com/anna.iv',
                ],
                'message' => ['id' => 'mid.customer.1', 'date' => 1797162900, 'text' => 'Здравствуйте'],
                'chat' => [
                    'id' => $conversation->id,
                    'name' => '@anna.iv',
                    'url' => 'https://www.instagram.com/anna.iv',
                ],
            ]]);
    });

    it('passes an image to Bitrix24 as a link to the connector that returns the file from Meta', function () {
        $account = connectedAccount();
        Conversation::factory()->for($account, 'account')->create(['igsid' => '5550001']);
        Http::fake([
            bitrixRestUrl($account->portal, 'imconnector.send.messages') => Http::response(bitrixMessageAccepted(4021)),
            'cdn.example.test/photo' => Http::response('jpeg-bytes', 200, ['Content-Type' => 'image/jpeg']),
        ]);

        postInstagramNotification(instagramNotification('17841400000000001', customerMessaging([
            'text' => null,
            'attachments' => [['type' => 'image', 'payload' => ['url' => 'https://cdn.example.test/photo']]],
        ])))->assertOk();

        $handedOver = data_get(
            Http::recorded(fn (Request $request) => str_contains($request->url(), 'imconnector.send.messages'))->sole()[0]->data(),
            'MESSAGES.0.message',
        );
        $link = data_get($handedOver, 'files.0.url');

        expect(array_keys($handedOver))->toBe(['id', 'date', 'files']);
        expect($handedOver['files'])->toHaveCount(1);
        expect($handedOver['files'][0]['name'])->toBe('image.jpg');
        expect($link)->toStartWith('https://connector.test/instagram/attachments/'.Message::sole()->id.'/0/image.jpg?');
        expect($this->get($link)->assertOk()->streamedContent())->toBe('jpeg-bytes');
    });

    it('hands a file over again, apart from the text, when Bitrix24 answers that it did not take it', function () {
        $account = connectedAccount();
        Conversation::factory()->for($account, 'account')->create(['igsid' => '5550001']);
        Http::fake([
            bitrixRestUrl($account->portal, 'imconnector.send.messages') => Http::sequence()
                ->push(bitrixMessageAccepted(4021, []))
                ->push(bitrixMessageAccepted(4021, [501])),
        ]);

        postInstagramNotification(instagramNotification('17841400000000001', customerMessaging([
            'text' => 'Вот снимок',
            'attachments' => [['type' => 'image', 'payload' => ['url' => 'https://cdn.example.test/photo']]],
        ])))->assertOk();

        $handedOver = Http::recorded()->map(fn (array $exchange) => $exchange[0]->data()['MESSAGES']);
        expect($handedOver)->toHaveCount(2);
        [$whole, $again] = $handedOver->all();

        expect($again)->toHaveCount(1);
        expect($again[0]['user'])->toBe($whole[0]['user']);
        expect($again[0]['chat'])->toBe($whole[0]['chat']);
        expect(array_keys($again[0]['message']))->toBe(['id', 'date', 'files']);
        expect($again[0]['message']['id'])->toBe('mid.customer.1:file0:1');
        expect($again[0]['message']['files'])->toHaveCount(1);
        expect($again[0]['message']['files'][0]['name'])->toBe('image.jpg');
        expect($again[0]['message']['files'][0]['url'])
            ->toStartWith('https://connector.test/instagram/attachments/'.Message::sole()->id.'/0/image.jpg?');
        expect(Message::sole())
            ->bitrix_push_attempts->toBe(2)
            ->bitrix_lacks_files->toBeFalse();
    });

    it('waits half a minute before it hands a file over again', function () {
        Queue::fake([PushFilesToBitrixAgainJob::class]);
        $account = connectedAccount();
        Conversation::factory()->for($account, 'account')->create(['igsid' => '5550001']);
        Http::fake([
            bitrixRestUrl($account->portal, 'imconnector.send.messages') => Http::response(bitrixMessageAccepted(4021, [])),
        ]);

        postInstagramNotification(instagramNotification('17841400000000001', customerMessaging([
            'attachments' => [['type' => 'image', 'payload' => ['url' => 'https://cdn.example.test/photo']]],
        ])))->assertOk();

        Http::assertSentCount(1);
        Queue::assertPushed(fn (PushFilesToBitrixAgainJob $job) => $job->messageId === Message::sole()->id
            && $job->positions === [0]
            && $job->attempt === 1
            && $job->delay === 30);
    });

    it('gives a file up after two repeated hand-overs Bitrix24 did not take either', function () {
        $account = connectedAccount();
        Conversation::factory()->for($account, 'account')->create(['igsid' => '5550001']);
        Http::fake([
            bitrixRestUrl($account->portal, 'imconnector.send.messages') => Http::response(bitrixMessageAccepted(4021, [])),
        ]);

        postInstagramNotification(instagramNotification('17841400000000001', customerMessaging([
            'attachments' => [['type' => 'image', 'payload' => ['url' => 'https://cdn.example.test/photo']]],
        ])))->assertOk();

        expect(Http::recorded()->map(fn (array $exchange) => data_get($exchange[0]->data(), 'MESSAGES.*.message.id'))->all())->toBe([
            ['mid.customer.1'],
            ['mid.customer.1:file0:1'],
            ['mid.customer.1:file0:2'],
        ]);
        expect(Message::sole())
            ->status->toBe(MessageStatus::Delivered)
            ->bitrix_lacks_files->toBeTrue();
    });

    it('does not hand a file over again when Bitrix24 answers that it took it', function () {
        $account = connectedAccount();
        Conversation::factory()->for($account, 'account')->create(['igsid' => '5550001']);
        Http::fake([
            bitrixRestUrl($account->portal, 'imconnector.send.messages') => Http::response(bitrixMessageAccepted(4021, [501])),
        ]);

        postInstagramNotification(instagramNotification('17841400000000001', customerMessaging([
            'attachments' => [['type' => 'image', 'payload' => ['url' => 'https://cdn.example.test/photo']]],
        ])))->assertOk();

        Http::assertSentCount(1);
    });

    it('hands over again only the files Bitrix24 still lacks, each as a chat message of its own', function (array $answerAboutSecondFile) {
        $account = connectedAccount();
        Conversation::factory()->for($account, 'account')->create(['igsid' => '5550001']);
        $firstRepeat = bitrixMessageAccepted(4021, [502], []);
        $firstRepeat['result']['DATA']['RESULT'][1] = $answerAboutSecondFile;
        Http::fake([
            bitrixRestUrl($account->portal, 'imconnector.send.messages') => Http::sequence()
                ->push(bitrixMessageAccepted(4021, [501]))
                ->push($firstRepeat)
                ->push(bitrixMessageAccepted(4021, [503])),
        ]);

        postInstagramNotification(instagramNotification('17841400000000001', customerMessaging([
            'attachments' => [
                ['type' => 'image', 'payload' => ['url' => 'https://cdn.example.test/photo']],
                ['type' => 'video', 'payload' => ['url' => 'https://cdn.example.test/clip']],
            ],
        ])))->assertOk();

        $handedOver = Http::recorded()->map(fn (array $exchange) => $exchange[0]->data()['MESSAGES']);

        expect($handedOver->map(fn (array $chatMessages) => data_get($chatMessages, '*.message.id'))->all())->toBe([
            ['mid.customer.1'],
            ['mid.customer.1:file0:1', 'mid.customer.1:file1:1'],
            ['mid.customer.1:file1:2'],
        ]);
        expect(data_get($handedOver[1], '*.message.files.*.name'))->toBe(['image.jpg', 'video.mp4']);
        expect(data_get($handedOver[2], '0.message.files.0.url'))
            ->toStartWith('https://connector.test/instagram/attachments/'.Message::sole()->id.'/1/video.mp4?');
    })->with([
        'Bitrix24 did not download it' => [['SUCCESS' => true, 'message' => ['files' => []]]],
        'Bitrix24 rejected the chat message' => [['SUCCESS' => false, 'ERRORS' => ['Сообщение не принято']]],
    ]);

    it('does not hand a file of a reply written in the Instagram app over again, and remembers that Bitrix24 lacks it', function () {
        $account = connectedAccount(['echo_user_id' => 42]);
        Conversation::factory()->for($account, 'account')->create(['igsid' => '5550001']);
        Http::fake([
            bitrixRestUrl($account->portal, 'imconnector.send.messages') => Http::response(bitrixMessageAccepted(4021, [])),
        ]);
        $reply = echoMessaging('mid.app.1', 'Схема проезда');
        $reply['message']['attachments'] = [['type' => 'image', 'payload' => ['url' => 'https://cdn.example.test/map']]];

        postInstagramNotification(instagramNotification('17841400000000001', $reply))->assertOk();

        Http::assertSentCount(1);
        expect(Message::sole())
            ->status->toBe(MessageStatus::Delivered)
            ->bitrix_lacks_files->toBeTrue();
    });

    it('describes an attachment that is not a file in the text of the message', function () {
        $account = connectedAccount();
        Conversation::factory()->for($account, 'account')->create(['igsid' => '5550001']);
        Http::fake([
            bitrixRestUrl($account->portal, 'imconnector.send.messages') => Http::response(bitrixMessageAccepted(4021)),
        ]);

        postInstagramNotification(instagramNotification('17841400000000001', customerMessaging([
            'text' => 'Смотрите',
            'attachments' => [['type' => 'share', 'payload' => ['url' => 'https://www.instagram.com/p/abc/']]],
        ])))->assertOk();

        Http::assertSent(fn (Request $request) => data_get($request->data(), 'MESSAGES.0.message.text')
            === "Смотрите\n[Вложение: share] https://www.instagram.com/p/abc/");
    });

    it('opens the messaging window from the time of the customer message', function () {
        $account = connectedAccount();
        $conversation = Conversation::factory()->for($account, 'account')->create([
            'igsid' => '5550001',
            'last_customer_activity_at' => '2026-12-01 09:00:00',
        ]);
        Http::fake([
            bitrixRestUrl($account->portal, 'imconnector.send.messages') => Http::response(bitrixMessageAccepted(4021)),
        ]);

        postInstagramNotification(instagramNotification('17841400000000001', customerMessaging()))->assertOk();

        expect($conversation->refresh()->last_customer_activity_at->toDateTimeString())->toBe('2026-12-13 11:55:00');
    });

    it('does not put the same message into the open line twice when Meta repeats the notification', function () {
        $account = connectedAccount();
        Conversation::factory()->for($account, 'account')->create(['igsid' => '5550001']);
        Http::fake([
            bitrixRestUrl($account->portal, 'imconnector.send.messages') => Http::response(bitrixMessageAccepted(4021)),
        ]);
        $notification = instagramNotification('17841400000000001', customerMessaging());

        postInstagramNotification($notification)->assertOk();
        postInstagramNotification($notification)->assertOk();

        expect(Message::count())->toBe(1);
        Http::assertSentCount(1);
    });

    it('hands over a stored message again when Bitrix24 did not accept it the first time', function () {
        $account = connectedAccount();
        Conversation::factory()->for($account, 'account')->create(['igsid' => '5550001']);
        Http::fake([
            bitrixRestUrl($account->portal, 'imconnector.send.messages') => Http::sequence()
                ->push(['error' => 'INTERNAL_SERVER_ERROR', 'error_description' => 'Internal server error'], 500)
                ->push(bitrixMessageAccepted(4021)),
        ]);
        $notification = instagramNotification('17841400000000001', customerMessaging());

        postInstagramNotification($notification)->assertServerError();
        postInstagramNotification($notification)->assertOk();

        expect(Message::sole()->status)->toBe(MessageStatus::Delivered);
        Http::assertSentCount(2);
    });

    it('keeps the dialog without a name when Instagram does not show the profile', function () {
        $account = connectedAccount();
        Http::fake([
            'graph.facebook.com/v27.0/5550001?*' => Http::response([
                'error' => ['message' => 'User consent is required to access user profile', 'code' => 230],
            ], 400),
            bitrixRestUrl($account->portal, 'imconnector.send.messages') => Http::response(bitrixMessageAccepted(4021)),
        ]);

        postInstagramNotification(instagramNotification('17841400000000001', customerMessaging()))->assertOk();

        Http::assertSent(fn (Request $request) => data_get($request->data(), 'MESSAGES.0.user') === [
            'id' => '5550001',
            'name' => 'Instagram',
        ]);
    });

    it('acknowledges and ignores a notification for an account that is not connected', function () {
        connectedAccount(['ig_user_id' => '17841499999999999']);
        Http::fake();

        postInstagramNotification(instagramNotification('17841400000000001', customerMessaging()))->assertOk();

        expect(Message::count())->toBe(0);
        Http::assertNothingSent();
    });

    it('acknowledges and ignores a notification for an account that was disconnected', function () {
        InstagramAccount::factory()->disconnected()->create(['ig_user_id' => '17841400000000001']);
        Http::fake();

        postInstagramNotification(instagramNotification('17841400000000001', customerMessaging()))->assertOk();

        expect(Message::count())->toBe(0);
        Http::assertNothingSent();
    });

    it('ignores the echo of a reply that was sent from Bitrix24', function () {
        $account = connectedAccount();
        $conversation = Conversation::factory()->for($account, 'account')->create(['igsid' => '5550001']);
        Message::factory()->for($conversation)->fromBitrix()->create(['mid' => 'mid.operator.1']);
        Http::fake();

        postInstagramNotification(instagramNotification('17841400000000001', echoMessaging('mid.operator.1', 'Добрый день!')))
            ->assertOk();

        expect(Message::count())->toBe(1);
        Http::assertNothingSent();
    });

    it('ignores the echo of a reply sent from Bitrix24 that Instagram reports under another form of its id', function () {
        $account = connectedAccount();
        $conversation = Conversation::factory()->for($account, 'account')->create(['igsid' => '5550001']);
        Message::factory()->for($conversation)->fromBitrix()->create(['mid' => instagramGraphMessageId()]);
        Http::fake();

        postInstagramNotification(instagramNotification('17841400000000001', echoMessaging(instagramWebhookMessageId(), 'Добрый день!')))
            ->assertOk();

        expect(Message::count())->toBe(1);
        Http::assertNothingSent();
    });

    it('takes an echo with an unfamiliar id for the echo of a reply with its text sent a moment ago, also when Meta repeats it later', function () {
        $account = connectedAccount();
        $conversation = Conversation::factory()->for($account, 'account')->create(['igsid' => '5550001']);
        Message::factory()->for($conversation)->fromBitrix()->withText('Добрый день!')->create(['mid' => 'mid.operator.1']);
        Http::fake();
        $notification = instagramNotification('17841400000000001', echoMessaging('mid.echo.1', 'Добрый день!'));

        postInstagramNotification($notification)->assertOk();
        $this->travel(5)->minutes();
        postInstagramNotification($notification)->assertOk();

        expect(Message::count())->toBe(1);
        Http::assertNothingSent();
    });

    it('shows a reply written in the Instagram app that repeats a reply sent from Bitrix24 more than two minutes ago', function () {
        $account = connectedAccount();
        $conversation = Conversation::factory()->for($account, 'account')->create(['igsid' => '5550001']);
        Message::factory()->for($conversation)->fromBitrix()->withText('Добрый день!')->create([
            'mid' => 'mid.operator.1',
            'sent_at' => now()->subSeconds(121),
        ]);
        Http::fake([
            bitrixRestUrl($account->portal, 'imconnector.send.messages') => Http::response(bitrixMessageAccepted(4021)),
        ]);

        postInstagramNotification(instagramNotification('17841400000000001', echoMessaging('mid.app.1', 'Добрый день!')))
            ->assertOk();

        expect(Message::where('mid', 'mid.app.1')->sole()->source)->toBe(MessageSource::InstagramApp);
        Http::assertSentCount(1);
    });

    it('shows a reply written in the Instagram app that repeats a reply sent from Bitrix24 whose own echo has already come', function () {
        $account = connectedAccount();
        $conversation = Conversation::factory()->for($account, 'account')->create(['igsid' => '5550001']);
        Message::factory()->for($conversation)->fromBitrix()->withText('Добрый день!')->create([
            'mid' => 'mid.operator.1',
            'echo_mid' => 'mid.echo.1',
        ]);
        Http::fake([
            bitrixRestUrl($account->portal, 'imconnector.send.messages') => Http::response(bitrixMessageAccepted(4021)),
        ]);

        postInstagramNotification(instagramNotification('17841400000000001', echoMessaging('mid.app.1', 'Добрый день!')))
            ->assertOk();

        expect(Message::where('mid', 'mid.app.1')->sole()->source)->toBe(MessageSource::InstagramApp);
        Http::assertSentCount(1);
    });

    it('shows a reply written in the Instagram app in the open line as the chosen employee', function () {
        $account = connectedAccount(['echo_user_id' => 42]);
        $conversation = Conversation::factory()->for($account, 'account')->create([
            'igsid' => '5550001',
            'name' => 'Анна Иванова',
            'username' => 'anna.iv',
            'last_customer_activity_at' => '2026-12-13 11:55:00',
        ]);
        Http::fake([
            bitrixRestUrl($account->portal, 'imconnector.send.messages') => Http::response(bitrixMessageAccepted(4021)),
        ]);

        postInstagramNotification(instagramNotification('17841400000000001', echoMessaging('mid.app.1', 'Ответили с телефона')))
            ->assertOk();

        expect(Message::sole())
            ->conversation_id->toBe($conversation->id)
            ->mid->toBe('mid.app.1')
            ->direction->toBe(MessageDirection::Outbound)
            ->source->toBe(MessageSource::InstagramApp)
            ->status->toBe(MessageStatus::Delivered);
        expect($conversation->refresh()->last_customer_activity_at->toDateTimeString())->toBe('2026-12-13 11:55:00');

        Http::assertSent(fn (Request $request) => data_get($request->data(), 'MESSAGES.0.user.id') === '5550001'
            && data_get($request->data(), 'MESSAGES.0.chat.id') === $conversation->id
            && data_get($request->data(), 'MESSAGES.0.message') === [
                'id' => 'mid.app.1',
                'date' => 1797163140,
                'text' => 'Ответили с телефона',
                'user_id' => 42,
            ]);
    });

    it('stores a reply from the Instagram app without showing it when no employee is chosen', function () {
        $account = connectedAccount(['echo_user_id' => null]);
        Conversation::factory()->for($account, 'account')->create(['igsid' => '5550001']);
        Http::fake();

        postInstagramNotification(instagramNotification('17841400000000001', echoMessaging('mid.app.1', 'Ответили с телефона')))
            ->assertOk();

        expect(Message::sole())
            ->source->toBe(MessageSource::InstagramApp)
            ->status->toBe(MessageStatus::Failed);
        Http::assertNothingSent();
    });
});
