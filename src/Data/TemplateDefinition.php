<?php

declare(strict_types=1);

namespace AvonezPosPrinterClient\AvonezPosPrinterClient\Data;

use AvonezPosPrinterClient\AvonezPosPrinterClient\Enums\PrinterType;

/**
 * A predefined layout the print server can draw, such as "pos/kot".
 *
 * $attributes holds the server's defaults, which double as the list of keys it
 * accepts: the server refuses an attribute it never declared, turning a
 * misspelled field into a 422 rather than a blank line on paper. An attribute
 * left out is not an error: the server falls back to the default saved in its
 * Settings, or to the layout's own demo value — so a receipt reading
 * "ACME Store, 123 Example Street" means a value was dropped.
 *
 * On top of its own attributes every template also accepts the business details
 * in DOCUMENT_ATTRIBUTES, which the server fills from Settings when they are
 * omitted. They are not in $attributes, so accepts() allows them explicitly.
 *
 * $page is the layout's default only. The real page comes from the printer the
 * job reaches, or from the Media sent with the job.
 */
final readonly class TemplateDefinition
{
    /**
     * Accepted by every template on top of its own attributes, each falling
     * back to the value saved in the print server's Settings.
     */
    public const array DOCUMENT_ATTRIBUTES = [
        'business_name',
        'business_phone',
        'business_tax_id',
        'tax_type',
        'header',
        'footer',
    ];

    /** Media spellings that mean a POS roll; "roll" is what an older server reports. */
    public const array RECEIPT_MEDIA = ['receipt', 'roll'];

    /** Media spellings that carry labels: a label printer's stock, or a sheet of them. */
    public const array LABEL_MEDIA = ['label', 'label_sheet'];

    /** Media spellings drawn for a page in a laser printer, a sheet of labels included. */
    public const array SHEET_MEDIA = ['sheet', 'label_sheet'];

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<string>  $required  Attributes the server insists on; empty when it does not say.
     * @param  list<string>  $itemKeys  Keys of one row in the layout's line-item list.
     * @param  string|null  $document  The kind of document drawn, e.g. "label" or "invoice".
     * @param  PrinterType|null  $printerType  The only type of printer this layout reaches.
     * @param  string|null  $mediaKind  The media it needs: "receipt" (a POS roll,
     *                                  spelled "roll" by older servers), "sheet",
     *                                  "label" or "label_sheet".
     */
    public function __construct(
        public string $key,
        public string $label,
        public ?string $stock = null,
        public ?PageSize $page = null,
        public array $attributes = [],
        public array $required = [],
        public array $itemKeys = [],
        public ?string $document = null,
        public ?PrinterType $printerType = null,
        public ?string $mediaKind = null,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromArray(array $payload): self
    {
        /** @var array<string, mixed> $attributes */
        $attributes = is_array($payload['attributes'] ?? null) ? $payload['attributes'] : [];

        return new self(
            key: (string) ($payload['key'] ?? ''),
            label: (string) ($payload['label'] ?? ''),
            stock: is_string($payload['stock'] ?? null) ? $payload['stock'] : null,
            page: is_array($payload['page'] ?? null) ? PageSize::fromArray($payload['page']) : null,
            attributes: $attributes,
            required: self::strings($payload['required'] ?? null),
            itemKeys: array_key_exists('item_keys', $payload)
                ? self::strings($payload['item_keys'])
                : self::itemKeysFrom($attributes),
            document: is_string($payload['document'] ?? null) ? $payload['document'] : null,
            printerType: is_string($payload['printer_type'] ?? null) ? PrinterType::tryFrom($payload['printer_type']) : null,
            mediaKind: is_string($payload['media'] ?? null) ? $payload['media'] : null,
        );
    }

    /**
     * @return list<string>
     */
    private static function strings(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, is_string(...))) : [];
    }

    /**
     * Without an explicit list, a row of the "items" default shows the keys.
     *
     * @param  array<string, mixed>  $attributes
     * @return list<string>
     */
    private static function itemKeysFrom(array $attributes): array
    {
        $items = $attributes['items'] ?? null;
        $first = is_array($items) ? reset($items) : false;

        return is_array($first) ? array_map(strval(...), array_keys($first)) : [];
    }

    /** The group a key belongs to: "pos" for "pos/kot". */
    public function group(): string
    {
        return str_contains($this->key, '/') ? (string) strstr($this->key, '/', true) : $this->key;
    }

    /**
     * The attribute names the server accepts for this template, the shared
     * business details included.
     *
     * @return list<string>
     */
    public function attributeNames(): array
    {
        return array_values(array_unique([...array_keys($this->attributes), ...self::DOCUMENT_ATTRIBUTES]));
    }

    /**
     * Only the attributes this layout declares as its own, without the shared
     * business details — the fields a form for this template should show.
     *
     * @return list<string>
     */
    public function ownAttributeNames(): array
    {
        return array_keys($this->attributes);
    }

    /**
     * The attributes the server insists on. Empty when it does not say, because
     * an omitted attribute falls back to a saved default rather than failing —
     * so "required" is only what the server declares, and only matters when the
     * call asks for strict validation.
     *
     * @return list<string>
     */
    public function requiredAttributeNames(): array
    {
        return $this->required;
    }

    /**
     * The keys one line item may carry.
     *
     * @return list<string>
     */
    public function itemKeys(): array
    {
        return $this->itemKeys;
    }

    /**
     * The keys in a payload that this layout never declared; empty when the
     * payload is acceptable.
     *
     * @param  array<string, mixed>  $attributes
     * @return list<string>
     */
    public function validate(array $attributes): array
    {
        return array_values(array_map(
            strval(...),
            array_filter(array_keys($attributes), fn (int|string $name): bool => ! $this->accepts((string) $name)),
        ));
    }

    public function accepts(string $attribute): bool
    {
        return array_key_exists($attribute, $this->attributes)
            || in_array($attribute, self::DOCUMENT_ATTRIBUTES, true);
    }

    /**
     * True for receipt layouts, which belong on a POS roll.
     *
     * The server reports "receipt"; "roll" is kept because an older print
     * server on the other end says that instead, and because the property's
     * published wording names it.
     */
    public function isReceipt(): bool
    {
        return in_array($this->mediaKind, self::RECEIPT_MEDIA, true)
            || ($this->mediaKind === null && ($this->page?->isRoll() ?? false));
    }

    /**
     * True for layouts that carry labels, one per row of "items": a label
     * printer's own stock, and a sheet of labels in a laser printer.
     */
    public function isLabel(): bool
    {
        return in_array($this->mediaKind, self::LABEL_MEDIA, true)
            || ($this->mediaKind === null && $this->group() === 'label');
    }

    /**
     * True for layouts drawn for a page in a laser printer, a sheet of labels
     * included — which is why this and isLabel() both answer true for
     * "a4/labels". The three predicates were never exclusive.
     */
    public function isDocument(): bool
    {
        return in_array($this->mediaKind, self::SHEET_MEDIA, true)
            || ($this->mediaKind === null && $this->group() === 'a4');
    }

    /**
     * True when the layout draws a grid of labels on a sheet, so the job needs
     * a media.label_format naming which sheet it is printed on.
     *
     * Read from what the server reports — "label_sheet" media, a label document
     * on sheet media, or label_format named outright in "required" — rather
     * than from the key, so a second sheet-label layout is covered too. The
     * server has the final say: a job missing the format is refused with a
     * message that names it.
     */
    public function needsLabelFormat(): bool
    {
        return $this->mediaKind === 'label_sheet'
            || ($this->document === 'label' && $this->mediaKind === 'sheet')
            || in_array('label_format', $this->required, true);
    }

    /**
     * Does this layout reach that printer? A template goes only to the type
     * holding its media, so asking first beats a 422.
     *
     * Unknown when the server named no printer type, in which case this is
     * true and the server decides.
     */
    public function reaches(PrinterType|PrinterInfo|null $printer): bool
    {
        $type = $printer instanceof PrinterInfo ? $printer->type : $printer;

        if (! $this->printerType instanceof PrinterType || ! $type instanceof PrinterType) {
            return true;
        }

        return $this->printerType->canonical() === $type->canonical();
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'label' => $this->label,
            'stock' => $this->stock,
            'page' => $this->page?->toArray(),
            'attributes' => $this->attributes,
            'required' => $this->required,
            'item_keys' => $this->itemKeys,
            'document' => $this->document,
            'printer_type' => $this->printerType?->value,
            'media' => $this->mediaKind,
        ];
    }
}
