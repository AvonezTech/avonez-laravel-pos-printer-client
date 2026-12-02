<?php

declare(strict_types=1);

namespace AvonezPosPrinterClient\AvonezPosPrinterClient\Data;

/**
 * A rendered job that was not printed: one PNG data URI per page, for showing
 * an operator what will come out of the printer before anything is sent.
 *
 * Returned both by POST /api/preview, which renders an uploaded file, and by
 * the template image endpoint, which renders a layout. The template endpoint
 * also reports the paper it drew for, so $template and $page are filled there
 * and $fileName is filled for an upload.
 */
final readonly class PreviewResult
{
    /**
     * @param  list<string>  $pages  PNG data URIs.
     */
    public function __construct(
        public array $pages = [],
        public ?PrinterInfo $printer = null,
        public ?string $fileName = null,
        public ?string $template = null,
        public ?PageSize $page = null,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromArray(array $payload): self
    {
        /** @var list<string> $pages */
        $pages = array_values(array_filter(
            is_array($payload['pages'] ?? null) ? $payload['pages'] : [],
            is_string(...),
        ));

        return new self(
            pages: $pages,
            printer: is_array($payload['printer'] ?? null) ? PrinterInfo::fromArray($payload['printer']) : null,
            fileName: is_string($payload['file_name'] ?? null) ? $payload['file_name'] : null,
            template: is_string($payload['template'] ?? null) ? $payload['template'] : null,
            page: is_array($payload['page'] ?? null) ? PageSize::fromArray($payload['page']) : null,
        );
    }

    public function pageCount(): int
    {
        return count($this->pages);
    }

    public function firstPage(): ?string
    {
        return $this->pages[0] ?? null;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'pages' => $this->pages,
            'printer' => $this->printer?->toArray(),
            'file_name' => $this->fileName,
            'template' => $this->template,
            'page' => $this->page?->toArray(),
        ];
    }
}
