<?php

namespace App\Models;

use Database\Factories\PortalFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A Bitrix24 portal that installed the application.
 *
 * @property array{access_token?: string, refresh_token?: string, expires_at?: int, application_token?: string}|null $credentials
 */
#[Fillable(['member_id', 'domain', 'credentials', 'is_active', 'connector_registered_at'])]
#[Hidden(['credentials'])]
class Portal extends Model
{
    /** @use HasFactory<PortalFactory> */
    use HasFactory, HasUuids;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'credentials' => 'encrypted:array',
            'is_active' => 'boolean',
            'connector_registered_at' => 'datetime',
        ];
    }

    /**
     * @return HasMany<InstagramAccount, $this>
     */
    public function instagramAccounts(): HasMany
    {
        return $this->hasMany(InstagramAccount::class);
    }

    public function accessToken(): ?string
    {
        return $this->credentials['access_token'] ?? null;
    }

    public function refreshToken(): ?string
    {
        return $this->credentials['refresh_token'] ?? null;
    }

    public function applicationToken(): ?string
    {
        return $this->credentials['application_token'] ?? null;
    }

    public function accessTokenExpired(): bool
    {
        return (int) ($this->credentials['expires_at'] ?? 0) <= now()->timestamp;
    }

    /**
     * Store a new token pair, keeping the other credentials.
     *
     * @param  array{access_token: string, refresh_token: string, expires_at: int}  $tokens
     */
    public function storeTokens(array $tokens): void
    {
        $this->credentials = [
            ...($this->credentials ?? []),
            'access_token' => $tokens['access_token'],
            'refresh_token' => $tokens['refresh_token'],
            'expires_at' => $tokens['expires_at'],
        ];

        $this->save();
    }

    public function storeApplicationToken(string $applicationToken): void
    {
        $this->credentials = [...($this->credentials ?? []), 'application_token' => $applicationToken];

        $this->save();
    }
}
