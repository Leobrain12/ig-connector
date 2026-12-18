<?php

namespace Database\Factories;

use App\Models\InstagramAccount;
use App\Models\Portal;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<InstagramAccount>
 */
class InstagramAccountFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'portal_id' => Portal::factory(),
            'ig_user_id' => (string) fake()->unique()->numberBetween(17_000_000_000_000, 17_999_999_999_999),
            'username' => fake()->unique()->userName(),
            'access_token' => 'instagram-access-token',
            'token_expires_at' => null,
            'line_id' => fake()->unique()->numberBetween(1, 100_000),
            'echo_user_id' => 1,
            'is_active' => true,
        ];
    }

    /**
     * An account whose login configuration limits the token to 60 days, three of which are left.
     */
    public function withTokenExpiringSoon(): static
    {
        return $this->state(['token_expires_at' => now()->addDays(3)]);
    }

    /**
     * An account Meta refused the token of at the last check.
     */
    public function withLostAccess(): static
    {
        return $this->state(['access_lost_at' => now()->subDay()]);
    }

    /**
     * An account whose owner keeps Direct messages closed to connected applications,
     * as the last check found.
     */
    public function withMessagingDisabled(): static
    {
        return $this->state(['messaging_disabled_at' => now()->subDay()]);
    }

    /**
     * An account with no employee chosen to show Instagram-app replies as.
     */
    public function withoutEchoUser(): static
    {
        return $this->state(['echo_user_id' => null]);
    }

    /**
     * An account that was disconnected from its open line.
     */
    public function disconnected(): static
    {
        return $this->state([
            'is_active' => false,
            'access_token' => null,
            'token_expires_at' => null,
            'line_id' => null,
        ]);
    }
}
