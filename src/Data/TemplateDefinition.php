<?php

declare(strict_types=1);

namespace AvonezPosPrinterClient\AvonezPosPrinterClient\Data;

/**
 * A predefined layout the print server can draw, such as "pos/kot".
 *
 * $attributes holds the server's defaults, which double as the list of keys it
 * accepts: the server refuses an attribute it never declared, turning a
 * misspelled field into a 422 rather than a blank line on paper. An attribute
 * left out is not an error: the server draws the layout's own demo value, so a
 * receipt reading "ACME Store, 123 Example Street" means a value was dropped.
 */
final readonly class TemplateDefinition
{
    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<string>  $required  Attributes the server insists on; empty when it does not say.
     * @param  list<string>  $itemKeys  Keys of one row in the layout's line-item list.
     */
    public function __construct(
        public string $key,
        public string $label,
        public ?string $stock = null,
        public ?PageSize $page = null,
        public array $attributes = [],
        public array $required = [],
        public array $itemKeys = [],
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
     * The attribute names the server accepts for this template.
     *
     * @return list<string>
     */
    public function attributeNames(): array
    {
        return array_keys($this->attributes);
    }

    /**
     * The attributes the server insists on. Empty when it does not say, because
     * an omitted attribute falls back to the layout's demo value rather than
     * failing — so "required" is only what the server declares.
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
            'required' => $this->required,
            'item_keys' => $this->itemKeys,
        ];
    }
}
