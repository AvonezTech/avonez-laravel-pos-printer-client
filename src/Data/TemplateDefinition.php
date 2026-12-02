<?php

declare(strict_types=1);

namespace AvonezPosPrinterClient\AvonezPosPrinterClient\Data;

/**
 * A predefined layout the print server can draw, such as "pos/kot".
 *
 * $attributes holds the server's defaults, which double as the list of keys it
 * accepts: the server refuses an attribute it never declared, turning a
 * misspelled field into a 422 rather than a blank line on paper.
 */
final readonly class TemplateDefinition
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function __construct(
        public string $key,
        public string $label,
        public ?string $stock = null,
        public ?PageSize $page = null,
        public array $attributes = [],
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
        );
    }

    /** The group a key belongs to: "pos" for "pos/kot". */
    public function group(): string
    {
        return str_contains($this->key, '/') ? (string) strstr($this->key, '/', true) : $this->key;
    }

    /**
     * The attribute names the server accepts for this template.
     *
     * @return list<string>
     */
    public function attributeNames(): array
    {
        return array_keys($this->attributes);
    }

    public function accepts(string $attribute): bool
    {
        return array_key_exists($attribute, $this->attributes);
    }

    /** True for receipt and label layouts, which belong on roll paper. */
    public function isReceipt(): bool
    {
        return $this->page?->isRoll() ?? false;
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
        ];
    }
}
