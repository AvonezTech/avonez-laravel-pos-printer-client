<?php

declare(strict_types=1);

namespace AvonezPosPrinterClient\AvonezPosPrinterClient\Data;

use AvonezPosPrinterClient\AvonezPosPrinterClient\Exceptions\PosPrinterException;

/**
 * The paper one job is drawn on, overriding the page for that job only.
 *
 * Sent as the "media" object to the template pdf, receipt and print endpoints.
 * Anything left out comes from the printer the job goes to, or from the
 * layout's own default when no printer is named — so this exists for the cases
 * where one job differs: a 58mm roll in a kitchen printer otherwise loaded with
 * 80mm, a run of labels starting part way down a part-used sheet.
 *
 * Values are checked here rather than left to a 422, because a bad width is a
 * programming mistake and the message reads better before the request leaves.
 */
final readonly class Media
{
    /** The POS roll widths the print server drives. */
    public const array PAPER_WIDTHS = [50, 57, 58, 76, 80, 112];

    /** The sheet sizes the print server draws documents on. */
    public const array PAGE_SIZES = ['a4', 'letter', 'legal', 'a5'];

    /**
     * @param  int|null  $paperWidthMm  POS roll width.
     * @param  string|null  $pageSize  Sheet size for laser documents.
     * @param  float|null  $labelWidthMm  Direct label width.
     * @param  float|null  $labelHeightMm  Direct label height.
     * @param  float|null  $labelGapMm  Gap between labels, 0 to 50.
     * @param  string|null  $labelFormat  A label sheet format id from labelFormats().
     * @param  int|null  $skip  Labels already used on the sheet, 0 to 999.
     *
     * @throws PosPrinterException for a value the print server would refuse.
     */
    public function __construct(
        public ?int $paperWidthMm = null,
        public ?string $pageSize = null,
        public ?float $labelWidthMm = null,
        public ?float $labelHeightMm = null,
        public ?float $labelGapMm = null,
        public ?string $labelFormat = null,
        public ?int $skip = null,
    ) {
        if ($paperWidthMm !== null && ! in_array($paperWidthMm, self::PAPER_WIDTHS, true)) {
            throw new PosPrinterException(sprintf(
                '%dmm is not a roll width the print server drives. Use one of: %s.',
                $paperWidthMm,
                implode(', ', array_map(static fn (int $width): string => $width.'mm', self::PAPER_WIDTHS)),
            ));
        }

        if ($pageSize !== null && ! in_array($pageSize, self::PAGE_SIZES, true)) {
            throw new PosPrinterException(sprintf(
                '"%s" is not a sheet size the print server draws. Use one of: %s.',
                $pageSize,
                implode(', ', self::PAGE_SIZES),
            ));
        }

        if ($labelGapMm !== null && ($labelGapMm < 0 || $labelGapMm > 50)) {
            throw new PosPrinterException('The gap between labels must be between 0 and 50 mm.');
        }

        if ($skip !== null && ($skip < 0 || $skip > 999)) {
            throw new PosPrinterException('The number of labels to skip must be between 0 and 999.');
        }
    }

    /** A POS roll of a given width. */
    public static function roll(int $paperWidthMm): self
    {
        return new self(paperWidthMm: $paperWidthMm);
    }

    /** A sheet size for a laser document. */
    public static function sheet(string $pageSize): self
    {
        return new self(pageSize: $pageSize);
    }

    /** One label's own size, for a label printer fed from a roll. */
    public static function label(float $widthMm, float $heightMm, ?float $gapMm = null): self
    {
        return new self(labelWidthMm: $widthMm, labelHeightMm: $heightMm, labelGapMm: $gapMm);
    }

    /**
     * A sheet of labels in a laser printer, named by one of the formats from
     * labelFormats(). $skip leaves the labels already peeled off this sheet
     * alone and starts on the next free one.
     */
    public static function labelSheet(LabelFormat|string $format, int $skip = 0): self
    {
        return new self(
            labelFormat: $format instanceof LabelFormat ? $format->id : $format,
            skip: $skip,
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     *
     * @throws PosPrinterException
     */
    public static function fromArray(array $payload): self
    {
        return new self(
            paperWidthMm: isset($payload['paper_width_mm']) ? (int) $payload['paper_width_mm'] : null,
            pageSize: is_string($payload['page_size'] ?? null) ? $payload['page_size'] : null,
            labelWidthMm: isset($payload['label_width_mm']) ? (float) $payload['label_width_mm'] : null,
            labelHeightMm: isset($payload['label_height_mm']) ? (float) $payload['label_height_mm'] : null,
            labelGapMm: isset($payload['label_gap_mm']) ? (float) $payload['label_gap_mm'] : null,
            labelFormat: is_string($payload['label_format'] ?? null) ? $payload['label_format'] : null,
            skip: isset($payload['skip']) ? (int) $payload['skip'] : null,
        );
    }

    /** Start a run on the next free label of a part-used sheet. */
    public function skipping(int $labels): self
    {
        return new self(
            paperWidthMm: $this->paperWidthMm,
            pageSize: $this->pageSize,
            labelWidthMm: $this->labelWidthMm,
            labelHeightMm: $this->labelHeightMm,
            labelGapMm: $this->labelGapMm,
            labelFormat: $this->labelFormat,
            skip: $labels,
        );
    }

    /** True when nothing is overridden, so the object can be left off a request. */
    public function isEmpty(): bool
    {
        return $this->toArray() === [];
    }

    /**
     * Only the keys that are set: an omitted key means "take it from the
     * printer", which is not the same as sending null.
     *
     * @return array<string, int|float|string>
     */
    public function toArray(): array
    {
        /** @var array<string, int|float|string> $values */
        $values = array_filter([
            'paper_width_mm' => $this->paperWidthMm,
            'page_size' => $this->pageSize,
            'label_width_mm' => $this->labelWidthMm,
            'label_height_mm' => $this->labelHeightMm,
            'label_gap_mm' => $this->labelGapMm,
            'label_format' => $this->labelFormat,
            'skip' => $this->skip,
        ], static fn (mixed $value): bool => $value !== null);

        return $values;
    }
}
