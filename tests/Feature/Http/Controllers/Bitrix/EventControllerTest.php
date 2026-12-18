<?php

use App\Enums\MessageDirection;
use App\Enums\MessageSource;
use App\Enums\MessageStatus;
use App\Enums\WebhookStatus;
use App\Models\Conversation;
use App\Models\InstagramAccount;
use App\Models\Message;
use App\Models\Portal;
use App\Models\WebhookEvent;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * A dialog of an account that serves open line 3, already known to Bitrix24 as chat 4021.
 *
 * @param  array<string, mixed>  $attributes
 */
function openLineConversation(array $attributes = [], ?Portal $portal = null): Conversation
{
    $account = InstagramAccount::factory()
        ->for($portal ?? Portal::factory())
        ->create(['ig_user_id' => '17841400000000001', 'line_id' => 3]);

    return Conversation::factory()->for($account, 'account')->create([
        'igsid' => '5550001',
        'bitrix_chat_id' => 4021,
        ...$attributes,
    ]);
}

/**
 * The ONIMCONNECTORMESSAGEADD event for a message an operator wrote in chat 4021.
 *
 * @return array<string, mixed>
 */
function operatorMessageEvent(Conversation $conversation, string $text = 'Добрый день!', ?Portal $portal = null): array
{
    return bitrixEventPayload($portal ?? $conversation->account->portal, 'ONIMCONNECTORMESSAGEADD', [
        'CONNECTOR' => 'igc_direct',
        'LINE' => '3',
        'MESSAGES' => [[
            'im' => ['chat_id' => '4021', 'message_id' => '9001'],
            'message' => ['user_id' => '8', 'text' => $text],
            'chat' => ['id' => $conversation->id],
        ]],
    ]);
}

function fakeInstagramAcceptsMessage(string $mid = 'mid.operator.1'): void
{
    Http::fake([
        'graph.facebook.com/v27.0/17841400000000001/messages' => Http::response(['recipient_id' => '5550001', 'message_id' => $mid]),
    ]);
}

function fakeOperatorNotice(Portal $portal): void
{
    Http::fake([bitrixRestUrl($portal, 'im.message.add') => Http::response(['result' => 77001])]);
}

function sentToInstagram(Request $request): bool
{
    return str_contains($request->url(), 'graph.facebook.com');
}

describe('authentication', function () {
    it('returns 403 and stores nothing when the application token is wrong', function () {
        $portal = Portal::factory()->create();
        Http::fake();

        $response = $this->post(route('bitrix.events'), bitrixEventPayload($portal, 'ONAPPUNINSTALL', [], [
            'application_token' => 'guessed-application-token',
        ]));

        $response->assertForbidden();
        expect(WebhookEvent::count())->toBe(0)->and($portal->refresh()->is_active)->toBeTrue();
        Http::assertNothingSent();
    });

    it('returns 403 for a portal that did not install the application', function () {
        $portal = Portal::factory()->make();

        $this->post(route('bitrix.events'), bitrixEventPayload($portal, 'ONAPPUNINSTALL', []))->assertForbidden();
    });

    it('accepts the first event of a portal by its access token and remembers the application token', function () {
        $portal = Portal::factory()->withoutApplicationToken()->create();
        Http::fake([
            bitrixRestUrl($portal, 'app.info') => Http::response(['result' => ['ID' => '11', 'CODE' => 'local.app-client-id']]),
        ]);

        $response = $this->post(route('bitrix.events'), bitrixEventPayload($portal, 'ONIMCONNECTORDIALOGSTART', [], [
            'application_token' => 'token-of-the-first-event',
        ]));

        $response->assertOk();
        expect($portal->refresh()->applicationToken())->toBe('token-of-the-first-event');
        Http::assertSent(fn (Request $request) => $request->url() === bitrixRestUrl($portal, 'app.info')
            && $request['auth'] === 'operator-access-token');
    });

    it('returns 403 for the first event when its access token belongs to another application', function () {
        $portal = Portal::factory()->withoutApplicationToken()->create();
        Http::fake([
            bitrixRestUrl($portal, 'app.info') => Http::response(['result' => ['ID' => '12', 'CODE' => 'local.another-application']]),
        ]);

        $response = $this->post(route('bitrix.events'), bitrixEventPayload($portal, 'ONIMCONNECTORDIALOGSTART', []));

        $response->assertForbidden();
        expect($portal->refresh()->applicationToken())->toBeNull();
    });

    it('keeps tokens out of the webhook journal', function () {
        $portal = Portal::factory()->create();

        $this->post(route('bitrix.events'), bitrixEventPayload($portal, 'ONIMCONNECTORDIALOGSTART', ['LINE' => '3']))
            ->assertOk();

        expect(WebhookEvent::sole())
            ->event->toBe('ONIMCONNECTORDIALOGSTART')
            ->status->toBe(WebhookStatus::Processed)
            ->payload->toMatchArray(['data' => ['LINE' => '3']]);
        expect(WebhookEvent::sole()->payload['auth'])->toMatchArray([
            'access_token' => '[redacted]',
            'application_token' => '[redacted]',
            'member_id' => $portal->member_id,
        ]);
    });
});

describe('operator message', function () {
    it('sends the reply to Instagram and confirms the delivery to Bitrix24', function () {
        $this->travelTo('2026-12-13 12:00:00');
        $conversation = openLineConversation(['last_customer_activity_at' => '2026-12-13 11:55:00']);
        $portal = $conversation->account->portal;
        fakeInstagramAcceptsMessage();
        Http::fake([bitrixRestUrl($portal, 'imconnector.send.status.delivery') => Http::response(['result' => true])]);

        $response = $this->post(route('bitrix.events'), operatorMessageEvent($conversation, '[b]Добрый день![/b][br]Ждём вас в 15:00'));

        $response->assertOk();

        expect(Message::sole())
            ->conversation_id->toBe($conversation->id)
            ->mid->toBe('mid.operator.1')
            ->direction->toBe(MessageDirection::Outbound)
            ->source->toBe(MessageSource::Bitrix)
            ->bitrix_message_id->toBe(9001)
            ->text->toBe("Добрый день!\nЖдём вас в 15:00")
            ->status->toBe(MessageStatus::Delivered);

        Http::assertSent(fn (Request $request) => $request->url() === 'https://graph.facebook.com/v27.0/17841400000000001/messages'
            && $request->hasHeader('Authorization', 'Bearer instagram-access-token')
            && $request->data() === [
                'recipient' => ['id' => '5550001'],
                'message' => ['text' => "Добрый день!\nЖдём вас в 15:00"],
            ]);
        Http::assertSent(fn (Request $request) => $request->url() === bitrixRestUrl($portal, 'imconnector.send.status.delivery')
            && $request['CONNECTOR'] === 'igc_direct'
            && $request['LINE'] === 3
            && $request['MESSAGES'] === [[
                'im' => ['chat_id' => 4021, 'message_id' => 9001],
                'message' => ['id' => ['mid.operator.1']],
                'chat' => ['id' => $conversation->id],
            ]]);
    });

    it('marks the reply as a human agent message between 24 hours and 7 days when the feature is on', function () {
        config(['connector.instagram.human_agent.enabled' => true]);
        $conversation = openLineConversation()->fresh();
        $conversation->update(['last_customer_activity_at' => now()->subDays(3)]);
        fakeInstagramAcceptsMessage();
        Http::fake([
            bitrixRestUrl($conversation->account->portal, 'imconnector.send.status.delivery') => Http::response(['result' => true]),
        ]);

        $this->post(route('bitrix.events'), operatorMessageEvent($conversation))->assertOk();

        Http::assertSent(fn (Request $request) => sentToInstagram($request)
            && $request['messaging_type'] === 'MESSAGE_TAG'
            && $request['tag'] === 'HUMAN_AGENT'
            && $request['message'] === ['text' => 'Добрый день!']);
    });

    it('does not call Instagram and explains the closed window when the customer wrote more than 7 days ago', function () {
        $this->travelTo('2026-12-13 12:00:00');
        config(['connector.instagram.human_agent.enabled' => true]);
        $conversation = openLineConversation(['last_customer_activity_at' => '2026-12-05 10:30:00']);
        $portal = $conversation->account->portal;
        fakeOperatorNotice($portal);

        $this->post(route('bitrix.events'), operatorMessageEvent($conversation))->assertOk();

        Http::assertNotSent(fn (Request $request) => sentToInstagram($request));
        Http::assertSent(fn (Request $request) => $request->url() === bitrixRestUrl($portal, 'im.message.add')
            && $request['DIALOG_ID'] === 'chat4021'
            && $request['SYSTEM'] === 'Y'
            && $request['auth'] === 'operator-access-token'
            && str_contains($request['MESSAGE'], 'окно переписки закрыто')
            && str_contains($request['MESSAGE'], '05.12.2026 10:30')
            && str_contains($request['MESSAGE'], 'в течение 7 дней'));
        expect(Message::sole())
            ->status->toBe(MessageStatus::Failed)
            ->mid->toBeNull();
    });

    it('treats the window as closed after 24 hours while the human agent feature is off', function () {
        $conversation = openLineConversation()->fresh();
        $conversation->update(['last_customer_activity_at' => now()->subHours(25)]);
        $portal = $conversation->account->portal;
        fakeOperatorNotice($portal);

        $this->post(route('bitrix.events'), operatorMessageEvent($conversation))->assertOk();

        Http::assertNotSent(fn (Request $request) => sentToInstagram($request));
        Http::assertSent(fn (Request $request) => $request->url() === bitrixRestUrl($portal, 'im.message.add')
            && str_contains($request['MESSAGE'], 'в течение 24 часов'));
    });

    it('explains that the customer has to write first in a dialog the business started', function () {
        $conversation = openLineConversation(['last_customer_activity_at' => null]);
        $portal = $conversation->account->portal;
        fakeOperatorNotice($portal);

        $this->post(route('bitrix.events'), operatorMessageEvent($conversation))->assertOk();

        Http::assertNotSent(fn (Request $request) => sentToInstagram($request));
        Http::assertSent(fn (Request $request) => $request->url() === bitrixRestUrl($portal, 'im.message.add')
            && str_contains($request['MESSAGE'], 'клиент ещё ни разу не написал'));
    });

    it('explains a refusal of Instagram to the operator', function (array $error, string $expectedNotice) {
        $conversation = openLineConversation();
        $portal = $conversation->account->portal;
        Http::fake(['graph.facebook.com/v27.0/17841400000000001/messages' => Http::response(['error' => $error], 400)]);
        fakeOperatorNotice($portal);

        $this->post(route('bitrix.events'), operatorMessageEvent($conversation))->assertOk();

        Http::assertSent(fn (Request $request) => $request->url() === bitrixRestUrl($portal, 'im.message.add')
            && str_contains($request['MESSAGE'], $expectedNotice));
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'imconnector.send.status.delivery'));
        expect(Message::sole())
            ->status->toBe(MessageStatus::Failed)
            ->error->toBe($error['message']);
    })->with([
        'outside the allowed window' => [
            ['message' => '(#10) This message is sent outside of allowed window.', 'code' => 10, 'error_subcode' => 2534022],
            'окно переписки закрыто',
        ],
        'revoked access token' => [
            ['message' => 'Error validating access token: The session has been invalidated.', 'code' => 190],
            'Переподключите Instagram',
        ],
        'any other error' => [
            ['message' => 'The requested user cannot be found.', 'code' => 100, 'error_subcode' => 2534014],
            'Ответ Instagram: The requested user cannot be found. (код 100/2534014)',
        ],
    ]);

    it('posts the notice with the application token when the token of the operator is refused', function () {
        $conversation = openLineConversation(['last_customer_activity_at' => null]);
        $portal = $conversation->account->portal;
        Http::fake([
            bitrixRestUrl($portal, 'im.message.add') => Http::sequence()
                ->push(['error' => 'expired_token', 'error_description' => 'The access token provided has expired.'], 401)
                ->push(['result' => 77001]),
        ]);

        $this->post(route('bitrix.events'), operatorMessageEvent($conversation))->assertOk();

        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request) => $request['auth'] === 'bitrix-access-token'
            && $request['DIALOG_ID'] === 'chat4021');
    });

    it('sends the reply once when Bitrix24 repeats the event', function () {
        $conversation = openLineConversation();
        fakeInstagramAcceptsMessage();
        Http::fake([
            bitrixRestUrl($conversation->account->portal, 'imconnector.send.status.delivery') => Http::response(['result' => true]),
        ]);
        $event = operatorMessageEvent($conversation);

        $this->post(route('bitrix.events'), $event)->assertOk();
        $this->post(route('bitrix.events'), $event)->assertOk();

        expect(Message::count())->toBe(1);
        expect(Http::recorded(fn (Request $request) => sentToInstagram($request)))->toHaveCount(1);
    });

    it('sends the reply after a retry when Instagram was temporarily unavailable', function () {
        $conversation = openLineConversation();
        Http::fake([
            'graph.facebook.com/v27.0/17841400000000001/messages' => Http::sequence()
                ->push(['error' => ['message' => 'An unexpected error has occurred.', 'code' => 2]], 503)
                ->push(['recipient_id' => '5550001', 'message_id' => 'mid.operator.1']),
            bitrixRestUrl($conversation->account->portal, 'imconnector.send.status.delivery') => Http::response(['result' => true]),
        ]);
        $event = operatorMessageEvent($conversation);

        $this->post(route('bitrix.events'), $event)->assertServerError();
        $this->post(route('bitrix.events'), $event)->assertOk();

        expect(Message::sole())
            ->status->toBe(MessageStatus::Delivered)
            ->mid->toBe('mid.operator.1');
    });

    it('does not send to the customer a reply that was written in the Instagram app and has just been shown in the chat', function () {
        $conversation = openLineConversation();
        $echo = Message::factory()->for($conversation)->fromInstagramApp('Ответили с телефона')->create();
        Http::fake();

        $this->post(route('bitrix.events'), operatorMessageEvent($conversation, 'Ответили с телефона'))->assertOk();

        Http::assertNothingSent();
        expect(Message::count())->toBe(1)
            ->and($echo->refresh()->bitrix_message_id)->toBe(9001);
    });

    it('sends to the customer neither copy of an Instagram-app reply that reached the chat twice because Bitrix24 lost its first answer', function () {
        $conversation = openLineConversation();
        $portal = $conversation->account->portal;
        Http::fake([
            bitrixRestUrl($portal, 'imconnector.send.messages') => Http::sequence()
                ->pushFailedConnection('cURL error 52: Empty reply from server')
                ->push(bitrixMessageAccepted(4021)),
        ]);
        $notification = instagramNotification('17841400000000001', [
            'sender' => ['id' => '17841400000000001'],
            'recipient' => ['id' => '5550001'],
            'timestamp' => 1797163140000,
            'message' => ['mid' => 'mid.app.1', 'text' => 'Ответили с телефона', 'is_echo' => true],
        ]);
        $firstCopy = operatorMessageEvent($conversation, 'Ответили с телефона');
        $secondCopy = operatorMessageEvent($conversation, 'Ответили с телефона');
        data_set($secondCopy, 'data.MESSAGES.0.im.message_id', '9002');

        postInstagramNotification($notification)->assertServerError();
        $this->post(route('bitrix.events'), $firstCopy)->assertOk();
        postInstagramNotification($notification)->assertOk();
        $this->post(route('bitrix.events'), $secondCopy)->assertOk();

        expect(Http::recorded(fn (Request $request) => sentToInstagram($request)))->toHaveCount(0);
        expect(Message::sole())
            ->source->toBe(MessageSource::InstagramApp)
            ->status->toBe(MessageStatus::Delivered);
    });

    it('does not send to the customer a reply from the Instagram app that reached Bitrix24 only after a late retry', function () {
        $conversation = openLineConversation();
        Message::factory()->for($conversation)->fromInstagramApp('Ответили с телефона')->handedToBitrixAgain()->create([
            'created_at' => now()->subMinutes(10),
        ]);
        Http::fake();

        $this->post(route('bitrix.events'), operatorMessageEvent($conversation, 'Ответили с телефона'))->assertOk();

        Http::assertNothingSent();
        expect(Message::count())->toBe(1);
    });

    it('does not take a photo without text that was sent from the Instagram app and has just been shown in the chat for a message of an operator', function () {
        $conversation = openLineConversation();
        $photo = Message::factory()->for($conversation)->fromInstagramApp('')->withImage('https://cdn.example.test/photo')->create();
        Http::fake();
        $report = operatorMessageEvent($conversation, '');
        data_set($report, 'data.MESSAGES.0.message.files', [['name' => 'image.jpg', 'type' => 'image', 'size' => 56717]]);

        $this->post(route('bitrix.events'), $report)->assertOk();

        Http::assertNothingSent();
        expect(Message::count())->toBe(1)
            ->and($photo->refresh()->bitrix_message_id)->toBe(9001);
    });

    it('does not send to the customer the notice Bitrix24 shows in place of a photo from the Instagram app it could not download', function () {
        $conversation = openLineConversation();
        $conversation->account->update(['echo_user_id' => 42]);
        $photo = Message::factory()->for($conversation)
            ->fromInstagramApp('')
            ->withImage('https://cdn.example.test/photo')
            ->lackingFilesInBitrix()
            ->create();
        Http::fake();
        $report = operatorMessageEvent($conversation, "[b]Файл не получен[/b]\n[i]Клиент отправил файл во вложении, но получить его не удалось.[/i]");
        data_set($report, 'data.MESSAGES.0.message.user_id', '42');

        $this->post(route('bitrix.events'), $report)->assertOk();

        Http::assertNothingSent();
        expect(Message::count())->toBe(1)
            ->and($photo->refresh()->bitrix_message_id)->toBe(9001);
    });

    it('sends a reply of an operator to the customer although a photo from the Instagram app has just been shown in the chat', function (array $photo, string $authorId, int $secondsLater) {
        $conversation = openLineConversation();
        $conversation->account->update(['echo_user_id' => 42]);
        Message::factory()->for($conversation)->fromInstagramApp('')->withImage('https://cdn.example.test/photo')->create($photo);
        fakeInstagramAcceptsMessage();
        Http::fake([
            bitrixRestUrl($conversation->account->portal, 'imconnector.send.status.delivery') => Http::response(['result' => true]),
        ]);
        $reply = operatorMessageEvent($conversation, 'Добрый день!');
        data_set($reply, 'data.MESSAGES.0.message.user_id', $authorId);

        $this->travel($secondsLater)->seconds();
        $this->post(route('bitrix.events'), $reply)->assertOk();

        expect(Http::recorded(fn (Request $request) => sentToInstagram($request)))->toHaveCount(1);
    })->with([
        'Bitrix24 downloaded the photo' => [['bitrix_lacks_files' => false], '42', 1],
        'the operator is not the employee the app replies are shown as' => [['bitrix_lacks_files' => true], '8', 1],
        'Bitrix24 has already reported its notice about the photo' => [['bitrix_lacks_files' => true, 'bitrix_message_id' => 9000], '42', 1],
        'two minutes have passed since the photo was shown' => [['bitrix_lacks_files' => true], '42', 121],
    ]);

    it('sends a reply of an operator that repeats the text of an Instagram-app reply Bitrix24 has already reported', function () {
        $conversation = openLineConversation();
        Message::factory()->for($conversation)->fromInstagramApp('Да')->create(['bitrix_message_id' => 9000]);
        fakeInstagramAcceptsMessage();
        Http::fake([
            bitrixRestUrl($conversation->account->portal, 'imconnector.send.status.delivery') => Http::response(['result' => true]),
        ]);

        $this->post(route('bitrix.events'), operatorMessageEvent($conversation, 'Да'))->assertOk();

        expect(Http::recorded(fn (Request $request) => sentToInstagram($request)))->toHaveCount(1);
        expect(Message::query()->where('source', MessageSource::Bitrix)->sole())
            ->bitrix_message_id->toBe(9001)
            ->status->toBe(MessageStatus::Delivered);
    });

    it('sends a reply of an operator that repeats an Instagram-app reply handed to Bitrix24 twice once two minutes have passed', function () {
        $conversation = openLineConversation();
        Message::factory()->for($conversation)->fromInstagramApp('Да')->handedToBitrixAgain()->create(['bitrix_message_id' => 9000]);
        fakeInstagramAcceptsMessage();
        Http::fake([
            bitrixRestUrl($conversation->account->portal, 'imconnector.send.status.delivery') => Http::response(['result' => true]),
        ]);

        $this->travel(121)->seconds();
        $this->post(route('bitrix.events'), operatorMessageEvent($conversation, 'Да'))->assertOk();

        expect(Http::recorded(fn (Request $request) => sentToInstagram($request)))->toHaveCount(1);
        expect(Message::query()->where('source', MessageSource::Bitrix)->sole())
            ->bitrix_message_id->toBe(9001)
            ->status->toBe(MessageStatus::Delivered);
    });

    it('tells the operator that attachments are not sent when the message has no text', function () {
        $conversation = openLineConversation();
        $portal = $conversation->account->portal;
        fakeOperatorNotice($portal);

        $this->post(route('bitrix.events'), operatorMessageEvent($conversation, ''))->assertOk();

        Http::assertNotSent(fn (Request $request) => sentToInstagram($request));
        Http::assertSent(fn (Request $request) => $request->url() === bitrixRestUrl($portal, 'im.message.add')
            && str_contains($request['MESSAGE'], 'вложения из Битрикс24 в Instagram пока не передаются'));
    });

    it('does not send into a dialog of another portal and tells the operator the dialog is unknown', function () {
        $foreignConversation = openLineConversation();
        $portal = Portal::factory()->create();
        InstagramAccount::factory()->for($portal)->create(['line_id' => 3]);
        fakeOperatorNotice($portal);

        $this->post(route('bitrix.events'), operatorMessageEvent($foreignConversation, portal: $portal))->assertOk();

        Http::assertNotSent(fn (Request $request) => sentToInstagram($request));
        Http::assertSent(fn (Request $request) => $request->url() === bitrixRestUrl($portal, 'im.message.add')
            && str_contains($request['MESSAGE'], 'коннектор не знает этот диалог'));
        expect(Message::count())->toBe(0);
    });

    it('tells the operator when no Instagram account is connected to the line', function () {
        $conversation = openLineConversation();
        $portal = $conversation->account->portal;
        $conversation->account->deactivate();
        fakeOperatorNotice($portal);

        $this->post(route('bitrix.events'), operatorMessageEvent($conversation))->assertOk();

        Http::assertNotSent(fn (Request $request) => sentToInstagram($request));
        Http::assertSent(fn (Request $request) => $request->url() === bitrixRestUrl($portal, 'im.message.add')
            && str_contains($request['MESSAGE'], 'не подключён аккаунт Instagram'));
    });

    it('ignores a message that belongs to another connector of the portal', function () {
        $conversation = openLineConversation();
        Http::fake();
        $event = operatorMessageEvent($conversation);
        $event['data']['CONNECTOR'] = 'telegrambot';

        $this->post(route('bitrix.events'), $event)->assertOk();

        Http::assertNothingSent();
        expect(Message::count())->toBe(0);
    });
});

describe('lifecycle', function () {
    it('disconnects the account of a line the connector was switched off on and keeps the other lines', function () {
        $portal = Portal::factory()->create();
        $account = InstagramAccount::factory()->for($portal)->create(['line_id' => 3]);
        $otherLine = InstagramAccount::factory()->for($portal)->create(['line_id' => 4]);
        Http::fake(['graph.facebook.com/v27.0/*/subscribed_apps' => Http::response(['success' => true])]);

        $this->post(route('bitrix.events'), bitrixEventPayload($portal, 'ONIMCONNECTORSTATUSDELETE', [
            'connector' => 'igc_direct',
            'line' => '3',
        ]))->assertOk();

        expect($account->refresh())->is_active->toBeFalse()->line_id->toBeNull()->access_token->toBeNull();
        expect($otherLine->refresh()->is_active)->toBeTrue();
        Http::assertSentCount(1);
    });

    it('disconnects the account when its open line is deleted', function () {
        $portal = Portal::factory()->create();
        $account = InstagramAccount::factory()->for($portal)->create(['line_id' => 3]);
        Http::fake(['graph.facebook.com/v27.0/*/subscribed_apps' => Http::response(['success' => true])]);

        $this->post(route('bitrix.events'), bitrixEventPayload($portal, 'ONIMCONNECTORLINEDELETE', '3'))->assertOk();

        expect($account->refresh()->is_active)->toBeFalse();
    });

    it('does not touch the same line number of another portal', function () {
        $portal = Portal::factory()->create();
        $foreignAccount = InstagramAccount::factory()->create(['line_id' => 3]);
        Http::fake();

        $this->post(route('bitrix.events'), bitrixEventPayload($portal, 'ONIMCONNECTORLINEDELETE', '3'))->assertOk();

        expect($foreignAccount->refresh()->is_active)->toBeTrue();
        Http::assertNothingSent();
    });

    it('deactivates the portal and all its accounts when the application is removed', function () {
        $portal = Portal::factory()->create();
        $accounts = InstagramAccount::factory()->for($portal)->count(2)->create();
        Http::fake(['graph.facebook.com/v27.0/*/subscribed_apps' => Http::response(['success' => true])]);

        $response = $this->post(route('bitrix.events'), bitrixEventPayload($portal, 'ONAPPUNINSTALL', ['CLEAN' => '0'], [
            'access_token' => null,
        ]));

        $response->assertOk();
        expect($portal->refresh()->is_active)->toBeFalse();
        expect($accounts->map->refresh()->pluck('is_active')->all())->toBe([false, false]);
    });
});
