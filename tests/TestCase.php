<?php

declare(strict_types=1);

namespace AvonezPosPrinterClient\AvonezPosPrinterClient\Tests;

use AvonezPosPrinterClient\AvonezPosPrinterClient\AvonezPosPrinterClientServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [
            AvonezPosPrinterClientServiceProvider::class,
        ];
    }
}
