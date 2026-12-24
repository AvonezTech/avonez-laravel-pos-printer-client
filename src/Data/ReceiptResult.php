<?php

declare(strict_types=1);

namespace AvonezPosPrinterClient\AvonezPosPrinterClient\Data;

/**
 * The plain-text form of a receipt layout.
 *
 * This is the print server's legacy text rendering, useful for a text-mode
 * printer or for logging what was sent. It is not the bitmap a thermal printer
 * receives, and the server no longer renders one to look at: to show an
 * operator the job, render the layout as a PDF instead.
 *
 * Only POS layouts have a text form. A sheet or label layout is refused, with a
 * message saying it is drawn for paper that has none.
 */
final readonly class ReceiptResult
{
    /**
     * @param  list<string>  $lines
     */
    public function __construct(
        public string $text = '',
        public array $lines = [],
        public ?string $template = null,
        public ?PrinterInfo $printer = null,
        public int $columns = 48,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromArray(array $payload): self
    {
        /** @var list<string> $lines */
        $lines = array_values(array_filter(
            is_array($payload['lines'] ?? null) ? $payload['lines'] : [],
            is_string(...),
        ));

        return new self(
            text: (string) ($payload['text'] ?? ''),
            lines: $lines,
            template: is_string($payload['template'] ?? null) ? $payload['template'] : null,
            printer: is_array($payload['printer'] ?? null) ? PrinterInfo::fromArray($payload['printer']) : null,
            columns: (int) ($payload['columns'] ?? 48),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'text' => $this->text,
            'lines' => $this->lines,
            'template' => $this->template,
            'printer' => $this->printer?->toArray(),
            'columns' => $this->columns,
        ];
    }
}
