<?php

namespace App\Models;

use App\Enums\WebhookProvider;
use App\Enums\WebhookStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Throwable;

/**
 * Journal of incoming webhooks (Bitrix24 events and Meta notifications).
 *
 * @property array<string, mixed> $payload
 */
#[Fillable(['provider', 'event', 'status', 'payload', 'error', 'processed_at'])]
class WebhookEvent extends Model
{
    use HasUuids, MassPrunable;

    /**
     * Keys whose values never reach the journal.
     *
     * @var list<string>
     */
    private const array SECRET_KEYS = [
        'access_token',
        'refresh_token',
        'application_token',
        'client_secret',
        'auth_id',
        'refresh_id',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'provider' => WebhookProvider::class,
            'status' => WebhookStatus::class,
            'payload' => 'encrypted:array',
            'processed_at' => 'datetime',
        ];
    }

    /**
     * Write an incoming webhook to the journal with secrets removed.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function record(WebhookProvider $provider, ?string $event, array $payload): self
    {
        return self::create([
            'provider' => $provider,
            'event' => $event,
            'status' => WebhookStatus::Received,
            'payload' => self::redact($payload),
        ]);
    }

    /**
     * Replace secret values in a payload, at any depth.
     *
     * @param  array<array-key, mixed>  $payload
     * @return array<array-key, mixed>
     */
    public static function redact(array $payload): array
    {
        foreach ($payload as $key => $value) {
            if (is_string($key) && in_array(strtolower($key), self::SECRET_KEYS, true)) {
                $payload[$key] = '[redacted]';
            } elseif (is_array($value)) {
                $payload[$key] = self::redact($value);
            }
        }

        return $payload;
    }

    public function markProcessed(): void
    {
        $this->update(['status' => WebhookStatus::Processed, 'processed_at' => now(), 'error' => null]);
    }

    public function markFailed(Throwable $exception): void
    {
        $this->update([
            'status' => WebhookStatus::Failed,
            'processed_at' => now(),
            'error' => mb_substr($exception::class.': '.$exception->getMessage(), 0, 2000),
        ]);
    }

    /**
     * Journal entries past the retention period.
     *
     * @return Builder<WebhookEvent>
     */
    public function prunable(): Builder
    {
        return self::query()->where(
            'created_at',
            '<',
            now()->subDays((int) config('connector.webhook_log_retention_days')),
        );
    }
}
