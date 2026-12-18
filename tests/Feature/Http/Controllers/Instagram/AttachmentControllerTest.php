<?php

use App\Models\Message;
use App\Support\AttachmentLink;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * A customer message with one photo at https://cdn.example.test/photo.
 * A webhook named the message, so the Graph API knows it under another id.
 */
function messageWithPhoto(): Message
{
    return Message::factory()
        ->withImage('https://cdn.example.test/photo')
        ->create(['mid' => instagramWebhookMessageId()]);
}

/**
 * Address the fake of the Graph API answers a request for the attachments of that message at.
 */
function graphMessageUrl(): string
{
    return 'graph.facebook.com/v27.0/'.instagramGraphMessageId().'?fields=attachments';
}

describe('show', function () {
    it('returns the file read from Meta to the holder of a signed link', function () {
        $message = messageWithPhoto();
        Http::fake([
            'cdn.example.test/photo' => Http::response('jpeg-bytes', 200, ['Content-Type' => 'image/jpeg', 'Content-Length' => '10']),
        ]);

        $response = $this->get(AttachmentLink::for($message, 0, 'image.jpg'));

        $response->assertOk()
            ->assertDownload('image.jpg')
            ->assertHeader('Content-Type', 'image/jpeg')
            ->assertHeader('Content-Length', '10')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        expect($response->streamedContent())->toBe('jpeg-bytes');
    });

    it('returns 403 for a link that is not signed for this file', function (Closure $link) {
        $message = messageWithPhoto();
        Http::fake();

        $this->get($link($message))->assertForbidden();

        Http::assertNothingSent();
    })->with([
        'no signature' => [fn (Message $message): string => route('instagram.attachments.show', [$message, 0, 'image.jpg'])],
        'the signature of another file' => [fn (Message $message): string => str_replace(
            '/0/image.jpg',
            '/1/image.jpg',
            AttachmentLink::for($message, 0, 'image.jpg'),
        )],
    ]);

    it('keeps a link working for a week and returns 403 after that', function () {
        config(['connector.instagram.attachments.link_days' => 7]);
        $this->travelTo('2026-12-13 12:00:00');
        $message = messageWithPhoto();
        Http::fake([
            'cdn.example.test/photo' => Http::response('jpeg-bytes', 200, ['Content-Type' => 'image/jpeg']),
        ]);
        $link = AttachmentLink::for($message, 0, 'image.jpg');

        $this->travelTo('2026-12-20 11:59:00');
        $this->get($link)->assertOk();

        $this->travelTo('2026-12-20 12:00:01');
        $this->get($link)->assertForbidden();
    });

    it('asks Meta for a fresh address when the one that came with the message no longer works, and remembers it', function () {
        $message = messageWithPhoto();
        Http::fake([
            'cdn.example.test/photo' => Http::response('URL signature expired', 403),
            graphMessageUrl() => Http::response([
                'attachments' => ['data' => [['image_data' => [
                    'url' => 'https://cdn.example.test/fresh-photo',
                    'preview_url' => 'https://cdn.example.test/fresh-preview',
                ]]]],
                'id' => instagramGraphMessageId(),
            ]),
            'cdn.example.test/fresh-photo' => Http::response('jpeg-bytes', 200, ['Content-Type' => 'image/jpeg']),
        ]);

        $response = $this->get(AttachmentLink::for($message, 0, 'image.jpg'));

        $response->assertOk();
        expect($response->streamedContent())->toBe('jpeg-bytes');
        expect($message->refresh()->attachments)->toBe([['type' => 'image', 'url' => 'https://cdn.example.test/fresh-photo']]);
        Http::assertSent(fn (Request $request) => str_contains($request->url(), instagramGraphMessageId())
            && $request->hasHeader('Authorization', 'Bearer instagram-access-token'));
    });

    it('takes the fresh address of a video or of another file from where Meta puts it', function (array $attachment) {
        $message = messageWithPhoto();
        Http::fake([
            'cdn.example.test/photo' => Http::response('URL signature expired', 403),
            graphMessageUrl() => Http::response(['attachments' => ['data' => [$attachment]]]),
            'cdn.example.test/fresh-file' => Http::response('file-bytes'),
        ]);

        $response = $this->get(AttachmentLink::for($message, 0, 'image.jpg'));

        expect($response->assertOk()->streamedContent())->toBe('file-bytes');
    })->with([
        'a video' => [['video_data' => ['url' => 'https://cdn.example.test/fresh-file']]],
        'another file' => [['file_url' => 'https://cdn.example.test/fresh-file']],
    ]);

    it('returns 502 when Meta gives the file neither at the stored address nor at a fresh one', function (array $fakes) {
        $message = messageWithPhoto();
        Http::fake($fakes);

        $this->get(AttachmentLink::for($message, 0, 'image.jpg'))->assertStatus(502);

        expect($message->refresh()->attachments)->toBe([['type' => 'image', 'url' => 'https://cdn.example.test/photo']]);
    })->with([
        'Meta does not show the message' => [fn () => [
            'cdn.example.test/photo' => Http::response('URL signature expired', 403),
            graphMessageUrl() => Http::response(['error' => ['message' => 'An unknown error has occurred.', 'code' => 1]], 500),
        ]],
        'Meta shows no file in the message' => [fn () => [
            'cdn.example.test/photo' => Http::response('URL signature expired', 403),
            graphMessageUrl() => Http::response(['id' => instagramGraphMessageId()]),
        ]],
        'Meta cannot be reached' => [fn () => [
            'cdn.example.test/photo' => Http::failedConnection(),
            graphMessageUrl() => Http::failedConnection(),
        ]],
    ]);

    it('returns 502 when the fresh address does not work either', function () {
        $message = messageWithPhoto();
        Http::fake([
            'cdn.example.test/photo' => Http::response('URL signature expired', 403),
            graphMessageUrl() => Http::response(['attachments' => ['data' => [['image_data' => ['url' => 'https://cdn.example.test/fresh-photo']]]]]),
            'cdn.example.test/fresh-photo' => Http::response('Not found', 404),
        ]);

        $this->get(AttachmentLink::for($message, 0, 'image.jpg'))->assertStatus(502);
    });

    it('returns 404 for an attachment that is not a file, without asking Meta for anything', function () {
        $message = Message::factory()->create([
            'attachments' => [['type' => 'share', 'url' => 'https://www.instagram.com/p/abc/']],
        ]);
        Http::fake();

        $this->get(AttachmentLink::for($message, 0, 'file'))->assertNotFound();

        Http::assertNothingSent();
    });

    it('returns 502 for a file larger than the connector passes on', function () {
        config(['connector.instagram.attachments.max_megabytes' => 1]);
        $message = messageWithPhoto();
        Http::fake([
            'cdn.example.test/photo' => Http::response('jpeg-bytes', 200, ['Content-Length' => (string) (1024 * 1024 + 1)]),
        ]);

        $this->get(AttachmentLink::for($message, 0, 'image.jpg'))->assertStatus(502);
    });

    it('stops passing a file on at the limit when Meta does not say how large the file is', function () {
        config(['connector.instagram.attachments.max_megabytes' => 1]);
        $message = messageWithPhoto();
        Http::fake([
            'cdn.example.test/photo' => Http::response(str_repeat('a', 1024 * 1024 + 500)),
        ]);

        $response = $this->get(AttachmentLink::for($message, 0, 'image.jpg'));

        expect(strlen($response->assertOk()->streamedContent()))->toBe(1024 * 1024);
    });
});
