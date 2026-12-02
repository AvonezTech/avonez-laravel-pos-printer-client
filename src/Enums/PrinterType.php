<?php

declare(strict_types=1);

namespace AvonezPosPrinterClient\AvonezPosPrinterClient\Enums;

/**
 * The kinds of printer the print server drives.
 *
 * Mirrors the values the print server accepts for the "type" body parameter.
 */
enum PrinterType: string
{
    case THERMAL_BILL_PRINTER = 'thermal_bill_printer';

    case INKJET_OR_LASER_PRINTER = 'inkjet_or_laser_printer';

    /** True for roll-fed receipt and label hardware, which prints a bitmap. */
    public function isThermal(): bool
    {
        return $this === self::THERMAL_BILL_PRINTER;
    }

    public function label(): string
    {
        return match ($this) {
            self::THERMAL_BILL_PRINTER => 'Thermal bill printer',
            self::INKJET_OR_LASER_PRINTER => 'Inkjet or laser printer',
        };
    }
}
