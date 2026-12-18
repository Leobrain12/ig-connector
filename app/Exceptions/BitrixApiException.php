<?php

namespace App\Exceptions;

use Illuminate\Http\Client\Response;
use RuntimeException;

class BitrixApiException extends RuntimeException
{
    public function __construct(
        public readonly string $method,
        public readonly string $errorCode,
        public readonly string $description,
        public readonly int $status,
    ) {
        parent::__construct("Bitrix24 {$method} failed: {$errorCode} {$description}");
    }

    public static function fromResponse(string $method, Response $response): self
    {
        return new self(
            $method,
            (string) ($response->json('error') ?? 'HTTP_'.$response->status()),
            (string) ($response->json('error_description') ?? ''),
            $response->status(),
        );
    }
}
