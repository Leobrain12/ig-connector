<?php

namespace Database\Factories;

use App\Models\Portal;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Portal>
 */
class PortalFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'member_id' => fake()->unique()->md5(),
            'domain' => fake()->unique()->domainWord().'.bitrix24.ru',
            'credentials' => [
                'access_token' => 'bitrix-access-token',
                'refresh_token' => 'bitrix-refresh-token',
                'expires_at' => now()->addHour()->timestamp,
                'application_token' => 'bitrix-application-token',
            ],
            'is_active' => true,
        ];
    }

    /**
     * A portal that has not sent any event yet, so its application token is unknown.
     */
    public function withoutApplicationToken(): static
    {
        return $this->state(fn (array $attributes) => [
            'credentials' => collect($attributes['credentials'])->except('application_token')->all(),
        ]);
    }

    /**
     * A portal whose access token is past its lifetime.
     */
    public function withExpiredAccessToken(): static
    {
        return $this->state(fn (array $attributes) => [
            'credentials' => [...$attributes['credentials'], 'expires_at' => now()->subMinute()->timestamp],
        ]);
    }

    /**
     * A portal that removed the application.
     */
    public function inactive(): static
    {
        return $this->state(['is_active' => false]);
    }
}
