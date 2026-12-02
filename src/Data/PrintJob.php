<?php

declare(strict_types=1);

namespace AvonezPosPrinterClient\AvonezPosPrinterClient\Data;

use AvonezPosPrinterClient\AvonezPosPrinterClient\Enums\JobStatus;
use Carbon\CarbonImmutable;

/**
 * A print job as recorded by the print server.
 *
 * Returned by the print endpoints and by GET /api/jobs/{job}. A job that failed
 * carries the spooler's reason in $error, which is written for an operator.
 */
final readonly class PrintJob
{
    public function __construct(
        public int $id,
        public ?int $printerId = null,
        public ?string $printerName = null,
        public ?string $fileName = null,
        public ?string $mimeType = null,
        public int $copies = 1,
        public JobStatus $status = JobStatus::PENDING,
        public ?string $error = null,
        public ?string $source = null,
        public ?CarbonImmutable $createdAt = null,
        public ?CarbonImmutable $updatedAt = null,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromArray(array $payload): self
    {
        return new self(
            id: (int) ($payload['id'] ?? 0),
            printerId: isset($payload['printer_id']) ? (int) $payload['printer_id'] : null,
            printerName: is_string($payload['printer_name'] ?? null) ? $payload['printer_name'] : null,
            fileName: is_string($payload['file_name'] ?? null) ? $payload['file_name'] : null,
            mimeType: is_string($payload['mime_type'] ?? null) ? $payload['mime_type'] : null,
            copies: (int) ($payload['copies'] ?? 1),
            status: (is_string($payload['status'] ?? null) ? JobStatus::tryFrom($payload['status']) : null) ?? JobStatus::PENDING,
            error: is_string($payload['error'] ?? null) ? $payload['error'] : null,
            source: is_string($payload['source'] ?? null) ? $payload['source'] : null,
            createdAt: self::time($payload['created_at'] ?? null),
            updatedAt: self::time($payload['updated_at'] ?? null),
        );
    }

    public function printed(): bool
    {
        return $this->status->isSuccessful();
    }

    public function failed(): bool
    {
        return $this->status === JobStatus::FAILED;
    }

    private static function time(mixed $value): ?CarbonImmutable
    {
        return is_string($value) && $value !== '' ? CarbonImmutable::parse($value) : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'printer_id' => $this->printerId,
            'printer_name' => $this->printerName,
            'file_name' => $this->fileName,
            'mime_type' => $this->mimeType,
            'copies' => $this->copies,
            'status' => $this->status->value,
            'error' => $this->error,
            'source' => $this->source,
            'created_at' => $this->createdAt?->toIso8601ZuluString(),
            'updated_at' => $this->updatedAt?->toIso8601ZuluString(),
        ];
    }
}
