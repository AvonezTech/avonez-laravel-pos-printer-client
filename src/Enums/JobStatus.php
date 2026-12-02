<?php

declare(strict_types=1);

namespace AvonezPosPrinterClient\AvonezPosPrinterClient\Enums;

/**
 * The life of a print job as the print server records it.
 *
 * A job is created pending and settled the moment the spooler accepts or
 * refuses it, so a response carrying PENDING means the server recorded the job
 * but never reported an outcome.
 */
enum JobStatus: string
{
    case PENDING = 'pending';

    case PRINTED = 'printed';

    case FAILED = 'failed';

    public function isSettled(): bool
    {
        return $this !== self::PENDING;
    }

    public function isSuccessful(): bool
    {
        return $this === self::PRINTED;
    }
}
