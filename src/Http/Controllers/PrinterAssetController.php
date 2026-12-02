<?php

declare(strict_types=1);

namespace AvonezPosPrinterClient\AvonezPosPrinterClient\Http\Controllers;

use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Serves the browser client straight from the package.
 *
 * So the Livewire components work the moment the package is installed, with no
 * publish step and no build. Applications that would rather serve the file
 * themselves publish it with the assets tag and point the config at that URL.
 */
class PrinterAssetController
{
    public function __invoke(): BinaryFileResponse
    {
        return response()
            ->file(__DIR__.'/../../../public/avonez-pos-printer.js', [
                'Content-Type' => 'text/javascript; charset=utf-8',
                'Cache-Control' => 'public, max-age=3600',
            ]);
    }
}
