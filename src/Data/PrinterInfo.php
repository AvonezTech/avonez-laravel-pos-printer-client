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
 *
 * Which media fields come back depends on the type: a POS printer reports
 * paper_width_mm, a label printer its label size, a laser printer its page
 * size. Everything else is null, so read them through media() rather than
 * assuming a width is there.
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
        public ?float $labelWidthMm = null,
        public ?float $labelHeightMm = null,
        public ?string $pageSize = null,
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
            labelWidthMm: isset($payload['label_width_mm']) ? (float) $payload['label_width_mm'] : null,
            labelHeightMm: isset($payload['label_height_mm']) ? (float) $payload['label_height_mm'] : null,
            pageSize: is_string($payload['page_size'] ?? null) ? $payload['page_size'] : null,
        );
    }

    /**
     * Validation rules for a printer list a browser read from a print server
     * and posted back, under the given key.
     *
     * One source, because the pairing endpoint, the sync endpoint and both
     * Livewire components all take the same payload: a field missing from one
     * of them is silently dropped on the way into the database.
     *
     * Deliberately loose on type and connection — a newer print server may
     * report a kind this version has no case for, and refusing the whole list
     * over it would leave a terminal unable to pair.
     *
     * @return array<string, list<string>>
     */
    public static function rules(string $key = 'printers'): array
    {
        return [
            $key => ['array', 'max:200'],
            $key.'.*.id' => ['required', 'integer', 'min:1'],
            $key.'.*.name' => ['required', 'string', 'max:255'],
            $key.'.*.type' => ['nullable', 'string', 'max:64'],
            $key.'.*.connection' => ['nullable', 'string', 'max:64'],
            $key.'.*.paper_width_mm' => ['nullable', 'integer', 'min:1', 'max:2000'],
            $key.'.*.label_width_mm' => ['nullable', 'numeric', 'min:1', 'max:2000'],
            $key.'.*.label_height_mm' => ['nullable', 'numeric', 'min:1', 'max:2000'],
            $key.'.*.page_size' => ['nullable', 'string', 'max:32'],
            $key.'.*.is_default' => ['nullable', 'boolean'],
        ];
    }

    public function isThermal(): bool
    {
        return $this->type?->isThermal() ?? false;
    }

    public function isLabel(): bool
    {
        return $this->type?->isLabel() ?? false;
    }

    public function isDocument(): bool
    {
        return $this->type?->isDocument() ?? false;
    }

    /**
     * The paper this printer is loaded with, as a media override — useful for
     * drawing a job for one printer and sending it to another.
     *
     * Null when the server reported no media for it, in which case the layout's
     * own default applies.
     */
    public function media(): ?Media
    {
        $media = new Media(
            paperWidthMm: in_array($this->paperWidthMm, Media::PAPER_WIDTHS, true) ? $this->paperWidthMm : null,
            pageSize: in_array($this->pageSize, Media::PAGE_SIZES, true) ? $this->pageSize : null,
            labelWidthMm: $this->labelWidthMm,
            labelHeightMm: $this->labelHeightMm,
        );

        return $media->isEmpty() ? null : $media;
    }

    /**
     * @return array<string, mixed>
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
            'label_width_mm' => $this->labelWidthMm,
            'label_height_mm' => $this->labelHeightMm,
            'page_size' => $this->pageSize,
        ];
    }
}
