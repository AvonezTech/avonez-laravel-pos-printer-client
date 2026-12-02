<?php

declare(strict_types=1);

namespace AvonezPosPrinterClient\AvonezPosPrinterClient\Data;

use AvonezPosPrinterClient\AvonezPosPrinterClient\Enums\PrinterConnection;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Enums\PrinterType;

/**
 * A printer as the print server reports it from GET /api/printers.
 *
 * The id is the server's own, which is why it is stored as remote_id locally:
 * two print servers both number their printers from one.
 */
final readonly class PrinterInfo
{
    public function __construct(
        public int $id,
        public string $name,
        public ?PrinterType $type = null,
        public ?PrinterConnection $connection = null,
        public ?int $paperWidthMm = null,
        public bool $isDefault = false,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromArray(array $payload): self
    {
        return new self(
            id: (int) ($payload['id'] ?? 0),
            name: (string) ($payload['name'] ?? ''),
            type: is_string($payload['type'] ?? null) ? PrinterType::tryFrom($payload['type']) : null,
            connection: is_string($payload['connection'] ?? null) ? PrinterConnection::tryFrom($payload['connection']) : null,
            paperWidthMm: isset($payload['paper_width_mm']) ? (int) $payload['paper_width_mm'] : null,
            isDefault: (bool) ($payload['is_default'] ?? false),
        );
    }

    public function isThermal(): bool
    {
        return $this->type?->isThermal() ?? false;
    }

    /**
     * @return array{id: int, name: string, type: string|null, connection: string|null, paper_width_mm: int|null, is_default: bool}
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'type' => $this->type?->value,
            'connection' => $this->connection?->value,
            'paper_width_mm' => $this->paperWidthMm,
            'is_default' => $this->isDefault,
        ];
    }
}
