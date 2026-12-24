<?php

declare(strict_types=1);

namespace AvonezPosPrinterClient\AvonezPosPrinterClient\Enums;

/**
 * The kinds of printer the print server drives.
 *
 * Mirrors the values the print server accepts for the "type" body parameter.
 * The server reports pos, laser and label on GET /api/printers and still
 * accepts the two older spellings on a request, so both sets are cases here:
 * a device paired before the rename keeps reading back, and canonical() maps
 * an old value onto the one the server now reports.
 *
 * Which type a job may reach is decided by the template: pos/* needs a POS
 * printer, a4/* a laser printer and label/* a label printer.
 */
enum PrinterType: string
{
    case POS = 'pos';

    case LASER = 'laser';

    case LABEL = 'label';

    /** Older spelling of POS, still accepted by the server. */
    case THERMAL_BILL_PRINTER = 'thermal_bill_printer';

    /** Older spelling of LASER, still accepted by the server. */
    case INKJET_OR_LASER_PRINTER = 'inkjet_or_laser_printer';

    /**
     * The spelling the print server reports today.
     *
     * Call this before comparing a stored type with a freshly synced one, so a
     * printer paired as "thermal_bill_printer" still matches a server now
     * calling it "pos".
     */
    public function canonical(): self
    {
        return match ($this) {
            self::THERMAL_BILL_PRINTER => self::POS,
            self::INKJET_OR_LASER_PRINTER => self::LASER,
            default => $this,
        };
    }

    /** True for an older spelling the server keeps accepting. */
    public function isLegacy(): bool
    {
        return $this === self::THERMAL_BILL_PRINTER || $this === self::INKJET_OR_LASER_PRINTER;
    }

    /** True for roll-fed receipt and label hardware, which prints a bitmap. */
    public function isThermal(): bool
    {
        return match ($this->canonical()) {
            self::POS, self::LABEL => true,
            default => false,
        };
    }

    /** True for the roll receipt printer at a till. */
    public function isReceipt(): bool
    {
        return $this->canonical() === self::POS;
    }

    /** True for label hardware, which takes label/* layouts. */
    public function isLabel(): bool
    {
        return $this->canonical() === self::LABEL;
    }

    /** True for sheet hardware, which takes a4/* layouts. */
    public function isDocument(): bool
    {
        return $this->canonical() === self::LASER;
    }

    /**
     * The media a printer of this type holds, as the templates endpoint names
     * it: a template reaches only the printer type holding its own media.
     */
    public function media(): string
    {
        return match ($this->canonical()) {
            self::POS => 'roll',
            self::LABEL => 'label',
            default => 'sheet',
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::POS => 'POS printer',
            self::LASER => 'Laser or inkjet printer',
            self::LABEL => 'Label printer',
            self::THERMAL_BILL_PRINTER => 'Thermal bill printer',
            self::INKJET_OR_LASER_PRINTER => 'Inkjet or laser printer',
        };
    }

    /**
     * The types the server reports, without the older spellings — the set to
     * offer in a picker.
     *
     * @return list<self>
     */
    public static function current(): array
    {
        return [self::POS, self::LASER, self::LABEL];
    }

    /**
     * Every value that means this type, old spelling included, for a database
     * query over printers synced at different times.
     *
     * @return list<string>
     */
    public static function valuesFor(self ...$types): array
    {
        $canonical = array_map(static fn (self $type): self => $type->canonical(), $types);

        return array_values(array_map(
            static fn (self $case): string => $case->value,
            array_filter(self::cases(), static fn (self $case): bool => in_array($case->canonical(), $canonical, true)),
        ));
    }
}
