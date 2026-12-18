<?php

namespace Database\Factories;

use App\Enums\MessageDirection;
use App\Enums\MessageSource;
use App\Enums\MessageStatus;
use App\Models\Conversation;
use App\Models\Message;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Message>
 */
class MessageFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $text = fake()->sentence();

        return [
            'conversation_id' => Conversation::factory(),
            'mid' => 'mid.'.fake()->unique()->sha1(),
            'direction' => MessageDirection::Inbound,
            'source' => MessageSource::Customer,
            'text' => $text,
            'text_hash' => Message::hashText($text),
            'status' => MessageStatus::Delivered,
            'sent_at' => now(),
        ];
    }

    /**
     * A reply an operator sent from Bitrix24 through this connector.
     */
    public function fromBitrix(): static
    {
        return $this->state([
            'direction' => MessageDirection::Outbound,
            'source' => MessageSource::Bitrix,
        ]);
    }

    /**
     * A message with the given text and the fingerprint of that text.
     */
    public function withText(string $text): static
    {
        return $this->state([
            'text' => $text,
            'text_hash' => Message::hashText($text),
        ]);
    }

    /**
     * A message that carries one image at the given address of Meta.
     */
    public function withImage(string $url): static
    {
        return $this->state([
            'attachments' => [['type' => 'image', 'url' => $url]],
        ]);
    }

    /**
     * A message whose file Bitrix24 could not download at the last hand-over: the chat
     * shows the notice of Bitrix24 about a file it did not get instead.
     */
    public function lackingFilesInBitrix(): static
    {
        return $this->state(['bitrix_lacks_files' => true]);
    }

    /**
     * A reply written in the Instagram app and already shown in the Bitrix24 chat.
     */
    public function fromInstagramApp(string $text): static
    {
        return $this->state([
            'direction' => MessageDirection::Outbound,
            'source' => MessageSource::InstagramApp,
            'text' => $text,
            'text_hash' => Message::hashText($text),
            'bitrix_push_attempts' => 1,
            'bitrix_pushed_at' => now(),
        ]);
    }

    /**
     * A message the connector had to hand to Bitrix24 a second time a moment ago, so the
     * chat may hold two copies of it.
     */
    public function handedToBitrixAgain(): static
    {
        return $this->state([
            'bitrix_push_attempts' => 2,
            'bitrix_pushed_at' => now(),
        ]);
    }
}
