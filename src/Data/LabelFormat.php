<?php

declare(strict_types=1);

namespace AvonezPosPrinterClient\AvonezPosPrinterClient\Data;

/**
 * One label sheet layout configured on the print server, from
 * GET /api/label-formats.
 *
 * A sheet of labels in a laser printer is a grid, not a page: the server needs
 * to know the cell size, how many fit across and down, and where the first one
 * starts, so these are set up once in the app's Settings and named by id on a
 * job. Pass the id as media.label_format when printing a4/labels.
 */
final readonly class LabelFormat
{
    public function __construct(
        public string $id,
        public string $name,
        public ?string $pageSize = null,
        public float $labelWidthMm = 0.0,
        public float $labelHeightMm = 0.0,
        public int $columns = 1,
        public int $rows = 1,
        public float $columnGapMm = 0.0,
        public float $rowGapMm = 0.0,
        public float $marginLeftMm = 0.0,
        public float $marginTopMm = 0.0,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromArray(array $payload): self
    {
        return new self(
            id: (string) ($payload['id'] ?? ''),
            name: (string) ($payload['name'] ?? ''),
            pageSize: is_string($payload['page_size'] ?? null) ? $payload['page_size'] : null,
            labelWidthMm: (float) ($payload['label_width_mm'] ?? 0),
            labelHeightMm: (float) ($payload['label_height_mm'] ?? 0),
            columns: max(1, (int) ($payload['columns'] ?? 1)),
            rows: max(1, (int) ($payload['rows'] ?? 1)),
            columnGapMm: (float) ($payload['column_gap_mm'] ?? 0),
            rowGapMm: (float) ($payload['row_gap_mm'] ?? 0),
            marginLeftMm: (float) ($payload['margin_left_mm'] ?? 0),
            marginTopMm: (float) ($payload['margin_top_mm'] ?? 0),
        );
    }

    /** How many labels one sheet holds. */
    public function perSheet(): int
    {
        return $this->columns * $this->rows;
    }

    /** How many sheets a run of this many labels fills. */
    public function sheetsFor(int $labels, int $skip = 0): int
    {
        return $labels <= 0 ? 0 : (int) ceil(($labels + max(0, $skip)) / $this->perSheet());
    }

    /**
     * The media object for printing on this format, optionally starting past
     * the labels already peeled off the sheet.
     */
    public function toMedia(int $skip = 0): Media
    {
        return Media::labelSheet($this, $skip);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'page_size' => $this->pageSize,
            'label_width_mm' => $this->labelWidthMm,
            'label_height_mm' => $this->labelHeightMm,
            'columns' => $this->columns,
            'rows' => $this->rows,
            'column_gap_mm' => $this->columnGapMm,
            'row_gap_mm' => $this->rowGapMm,
            'margin_left_mm' => $this->marginLeftMm,
            'margin_top_mm' => $this->marginTopMm,
        ];
    }
}
