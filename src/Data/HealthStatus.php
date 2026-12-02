<?php

declare(strict_types=1);

namespace AvonezPosPrinterClient\AvonezPosPrinterClient\Data;

/**
 * The answer from the print server's unauthenticated health check.
 *
 * Health says the server is running and reachable; it says nothing about the
 * token being valid, because the endpoint requires none. Pairing therefore
 * checks health and then lists printers, which does need the token.
 */
final readonly class HealthStatus
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public bool $ok,
        public string $status = '',
        public array $payload = [],
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromArray(array $payload): self
    {
        $status = (string) ($payload['status'] ?? '');

        return new self(
            ok: mb_strtolower($status) === 'ok',
            status: $status,
            payload: $payload,
        );
    }

    public static function unreachable(): self
    {
        return new self(ok: false, status: 'unreachable');
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return ['ok' => $this->ok, 'status' => $this->status, 'payload' => $this->payload];
    }
}
