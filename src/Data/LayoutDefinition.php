<?php

declare(strict_types=1);

namespace AvonezPosPrinterClient\AvonezPosPrinterClient\Data;

use AvonezPosPrinterClient\AvonezPosPrinterClient\Enums\PrinterType;
use Carbon\CarbonImmutable;

/**
 * A layout as the print server stores it, from the /api/layouts endpoints.
 *
 * Distinct from TemplateDefinition, deliberately. That object describes a
 * layout as a caller prints it — the page resolved against a printer, the
 * business details folded in, the attributes a job may send. This one describes
 * it as stored data: where it came from, whether an operator has turned it off
 * or hidden it, and the definition document itself, which is the thing to edit
 * and send back.
 *
 * $definition is carried as the server gave it, because the server owns its
 * shape: a layout is a document of blocks that the print server validates and
 * draws, and a second model of it in PHP would only drift.
 *
 * $enabled and $hidden live outside the definition, which is why they are
 * separate here too. A print server that predates them reports neither, so they
 * default to a layout that prints and is listed.
 */
final readonly class LayoutDefinition
{
    /**
     * @param  string  $origin  'built-in' (shipped with the app), 'override' (a
     *                          shipped layout replaced here) or 'custom' (added here).
     * @param  string  $media  'receipt', 'sheet', 'label' or 'label_sheet'.
     * @param  bool  $builtIn  True when the app ships a layout under this key, replaced or not.
     * @param  bool  $enabled  False withdraws it from the template endpoints entirely.
     * @param  bool  $hidden  True only keeps it out of the desktop app's own lists.
     * @param  array<string, mixed>  $definition  The stored definition document.
     */
    public function __construct(
        public string $key,
        public string $label,
        public string $origin,
        public string $media,
        public ?string $document = null,
        public bool $builtIn = true,
        public bool $enabled = true,
        public bool $hidden = false,
        public ?CarbonImmutable $updatedAt = null,
        public array $definition = [],
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromArray(array $payload): self
    {
        /** @var array<string, mixed> $definition */
        $definition = is_array($payload['definition'] ?? null) ? $payload['definition'] : [];

        return new self(
            key: (string) ($payload['key'] ?? ''),
            label: (string) ($payload['label'] ?? ''),
            origin: is_string($payload['origin'] ?? null) ? $payload['origin'] : 'built-in',
            media: is_string($payload['media'] ?? null) ? $payload['media'] : '',
            document: is_string($payload['document'] ?? null) ? $payload['document'] : null,
            builtIn: (bool) ($payload['built_in'] ?? true),
            /** Absent on a print server that predates the switches: a layout prints and is listed. */
            enabled: ($payload['enabled'] ?? true) !== false,
            hidden: ($payload['hidden'] ?? false) === true,
            updatedAt: is_string($payload['updated_at'] ?? null) && $payload['updated_at'] !== ''
                ? CarbonImmutable::parse($payload['updated_at'])
                : null,
            definition: $definition,
        );
    }

    /** The group a key belongs to: "pos" for "pos/kot". */
    public function group(): string
    {
        return str_contains($this->key, '/') ? (string) strstr($this->key, '/', true) : $this->key;
    }

    /** Shipped with the print server and not replaced here. */
    public function isShipped(): bool
    {
        return $this->origin === 'built-in';
    }

    /** A layout that ships with the print server, replaced by a definition saved here. */
    public function isReplaced(): bool
    {
        return $this->origin === 'override';
    }

    /** Added on this print server; deleting it removes it for good. */
    public function isOwn(): bool
    {
        return $this->origin === 'custom';
    }

    /**
     * The only type of printer this layout reaches, read from its group the way
     * the print server reads it: pos/* a POS printer, a4/* a laser printer,
     * label/* a label printer. Null for a group the server has no type for.
     */
    public function printerType(): ?PrinterType
    {
        return match ($this->group()) {
            'pos' => PrinterType::POS,
            'a4' => PrinterType::LASER,
            'label' => PrinterType::LABEL,
            default => null,
        };
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'label' => $this->label,
            'origin' => $this->origin,
            'media' => $this->media,
            'document' => $this->document,
            'built_in' => $this->builtIn,
            'enabled' => $this->enabled,
            'hidden' => $this->hidden,
            'updated_at' => $this->updatedAt?->toIso8601ZuluString(),
            'definition' => $this->definition,
        ];
    }
}
