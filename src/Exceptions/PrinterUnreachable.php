<?php

declare(strict_types=1);

namespace AvonezPosPrinterClient\AvonezPosPrinterClient\Exceptions;

use Throwable;

/**
 * No answer came back from the print server.
 *
 * Routine rather than exceptional here: the print server listens on the local
 * network, so a web server off that network cannot reach it at all. That is why
 * printing is driven from the browser, and why this exception explains the
 * split instead of reading as a bug.
 */
class PrinterUnreachable extends PosPrinterException
{
    public static function at(string $baseUrl, ?Throwable $previous = null): self
    {
        return new self(sprintf(
            'Could not reach the print server at %s. It only answers on its own local network, so this is expected when the application does not run on that network; print from the browser of a terminal that does.',
            $baseUrl,
        ), 0, $previous);
    }
}
