<?php

declare(strict_types=1);

namespace AvonezPosPrinterClient\AvonezPosPrinterClient\Data;

/**
 * The paper a template is drawn for.
 *
 * A null height is roll paper, which the print server cuts to the length the
 * content needs rather than to a page.
 */
final readonly class PageSize
{
    public function __construct(
        public float $widthMm,
        public ?float $heightMm = null,
        public float $marginMm = 0.0,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromArray(array $payload): self
    {
        return new self(
            widthMm: (float) ($payload['width_mm'] ?? 0),
            heightMm: isset($payload['height_mm']) ? (float) $payload['height_mm'] : null,
            marginMm: (float) ($payload['margin_mm'] ?? 0),
        );
    }

    /** True for continuous paper, where only the width is fixed. */
    public function isRoll(): bool
    {
        return $this->heightMm === null;
    }

    /**
     * @return array{width_mm: float, height_mm: float|null, margin_mm: float}
     */
    public function toArray(): array
    {
        return [
            'width_mm' => $this->widthMm,
            'height_mm' => $this->heightMm,
            'margin_mm' => $this->marginMm,
        ];
    }
}
