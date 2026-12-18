<?php

namespace App\Models;

use Database\Factories\InstagramAccountFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An Instagram professional account connected to one open line of a portal.
 */
#[Fillable([
    'portal_id',
    'ig_user_id',
    'username',
    'access_token',
    'token_expires_at',
    'access_lost_at',
    'messaging_disabled_at',
    'line_id',
    'echo_user_id',
    'is_active',
])]
#[Hidden(['access_token'])]
class InstagramAccount extends Model
{
    /** @use HasFactory<InstagramAccountFactory> */
    use HasFactory, HasUuids;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'token_expires_at' => 'datetime',
            'access_lost_at' => 'datetime',
            'messaging_disabled_at' => 'datetime',
            'line_id' => 'integer',
            'echo_user_id' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<Portal, $this>
     */
    public function portal(): BelongsTo
    {
        return $this->belongsTo(Portal::class);
    }

    /**
     * @return HasMany<Conversation, $this>
     */
    public function conversations(): HasMany
    {
        return $this->hasMany(Conversation::class);
    }

    /**
     * @param  Builder<InstagramAccount>  $query
     */
    #[Scope]
    protected function active(Builder $query): void
    {
        $query->where('is_active', true);
    }

    /**
     * Find the active account a webhook entry belongs to: Meta puts the id of the
     * Instagram professional account into `entry.id`.
     */
    public static function forWebhookEntry(string $entryId): ?self
    {
        return self::query()->active()->where('ig_user_id', $entryId)->first();
    }

    /**
     * Stop serving the account: drop the token and release the open line.
     */
    public function deactivate(): void
    {
        $this->update([
            'is_active' => false,
            'access_token' => null,
            'token_expires_at' => null,
            'access_lost_at' => null,
            'messaging_disabled_at' => null,
            'line_id' => null,
        ]);
    }

    /**
     * Remember when Meta first refused the token, until the account is connected again.
     */
    public function markAccessLost(): void
    {
        if ($this->access_lost_at === null) {
            $this->update(['access_lost_at' => now()]);
        }
    }

    /**
     * Remember when Instagram first refused to show the messages of the account, until
     * its owner opens them to connected applications.
     */
    public function markMessagingDisabled(): void
    {
        if ($this->messaging_disabled_at === null) {
            $this->update(['messaging_disabled_at' => now()]);
        }
    }

    /**
     * Whether the token has a lifetime that ends within the given number of days.
     */
    public function tokenExpiresWithin(int $days): bool
    {
        return $this->token_expires_at !== null && $this->token_expires_at->lessThan(now()->addDays($days));
    }

    public function profileUrl(): ?string
    {
        return $this->username ? "https://www.instagram.com/{$this->username}" : null;
    }
}
