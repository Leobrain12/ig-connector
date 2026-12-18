<?php

namespace Database\Factories;

use App\Models\Conversation;
use App\Models\InstagramAccount;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Conversation>
 */
class ConversationFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'instagram_account_id' => InstagramAccount::factory(),
            'igsid' => (string) fake()->unique()->numberBetween(1_000_000_000_000_000, 9_999_999_999_999_999),
            'name' => fake()->name(),
            'username' => fake()->userName(),
            'bitrix_chat_id' => fake()->unique()->numberBetween(1, 1_000_000),
            'last_customer_activity_at' => now()->subHour(),
            'profile_synced_at' => now(),
        ];
    }

    /**
     * The last message of the customer is the given number of days old.
     */
    public function customerWroteDaysAgo(int $days): static
    {
        return $this->state(['last_customer_activity_at' => now()->subDays($days)]);
    }

    /**
     * The business started the dialog and the customer has not answered yet.
     */
    public function withoutCustomerMessages(): static
    {
        return $this->state(['last_customer_activity_at' => null]);
    }
}
