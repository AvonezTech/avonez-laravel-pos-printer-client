<?php

declare(strict_types=1);

namespace AvonezPosPrinterClient\AvonezPosPrinterClient\Enums;

/**
 * How a printer is attached to the machine running the print server.
 */
enum PrinterConnection: string
{
    case USB = 'usb';

    case NETWORK = 'network';

    public function label(): string
    {
        return match ($this) {
            self::USB => 'USB',
            self::NETWORK => 'Network',
        };
    }
}
