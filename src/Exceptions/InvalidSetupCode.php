<?php

declare(strict_types=1);

namespace AvonezPosPrinterClient\AvonezPosPrinterClient\Exceptions;

/**
 * A scanned or pasted pairing payload was not a usable posprint:// setup code.
 */
class InvalidSetupCode extends PosPrinterException
{
    public static function scheme(string $payload): self
    {
        return new self(sprintf(
            'The pairing code must start with "posprint://setup", but "%s" was scanned. Scan the QR code on the print server pairing screen.',
            mb_strimwidth($payload, 0, 60, '...'),
        ));
    }

    public static function missing(string $parameter): self
    {
        return new self(sprintf(
            'The pairing code is missing its "%s" value. Reopen the pairing screen on the print server and scan the QR code again.',
            $parameter,
        ));
    }

    public static function url(string $url): self
    {
        return new self(sprintf(
            'The pairing code carries "%s", which is not a usable http or https address for the print server.',
            mb_strimwidth($url, 0, 60, '...'),
        ));
    }
}
