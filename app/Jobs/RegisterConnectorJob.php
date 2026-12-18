<?php

namespace App\Jobs;

use App\Actions\Bitrix\RegisterConnector;
use App\Models\Portal;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class RegisterConnectorJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public function __construct(public readonly string $portalId) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [10, 60, 300, 900];
    }

    public function handle(RegisterConnector $registerConnector): void
    {
        $portal = Portal::query()->where('is_active', true)->find($this->portalId);

        if ($portal !== null) {
            $registerConnector->handle($portal);
        }
    }
}
