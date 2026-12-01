<?php

declare(strict_types=1);

namespace AvonezPosPrinterClient\AvonezPosPrinterClient\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * @see \AvonezPosPrinterClient\AvonezPosPrinterClient\AvonezPosPrinterClient
 */
class AvonezPosPrinterClient extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return \AvonezPosPrinterClient\AvonezPosPrinterClient\AvonezPosPrinterClient::class;
    }
}
