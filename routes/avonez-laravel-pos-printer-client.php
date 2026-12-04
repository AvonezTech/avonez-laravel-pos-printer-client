<?php

declare(strict_types=1);

use AvonezPosPrinterClient\AvonezPosPrinterClient\Http\Controllers\PrinterAssetController;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Http\Controllers\PrinterDeviceController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Avonez POS Printer Client Routes
|--------------------------------------------------------------------------
|
| The device endpoints hand a signed-in operator the base URLs and tokens of
| their owner's print servers, which the browser needs because the print
| server answers only on the local network. They carry tokens, so they run
| behind the configured middleware; see the "routes" section of the config.
|
| The script route is deliberately outside that group: it is public static
| JavaScript with no secrets in it, and a login redirect on a <script> tag
| would break the page that needs it.
|
*/

$config = (array) config('avonez-laravel-pos-printer-client.routes', []);
$prefix = (string) ($config['prefix'] ?? 'avonez-pos-printer');
$name = (string) ($config['name_prefix'] ?? 'avonez-pos-printer.');

Route::prefix($prefix)->name($name)->group(function () use ($config): void {
    Route::get('avonez-pos-printer.js', PrinterAssetController::class)->name('script');

    Route::middleware((array) ($config['middleware'] ?? ['web', 'auth']))->group(function (): void {
        Route::get('devices', [PrinterDeviceController::class, 'index'])->name('devices.index');
        Route::post('devices', [PrinterDeviceController::class, 'store'])->name('devices.store');
        Route::get('devices/{device}', [PrinterDeviceController::class, 'show'])
            ->whereNumber('device')
            ->name('devices.show');
        Route::post('devices/{device}/sync', [PrinterDeviceController::class, 'sync'])
            ->whereNumber('device')
            ->name('devices.sync');
        Route::get('devices/{device}/jobs', [PrinterDeviceController::class, 'jobs'])
            ->whereNumber('device')
            ->name('devices.jobs.index');
        Route::post('devices/{device}/jobs', [PrinterDeviceController::class, 'recordJob'])
            ->whereNumber('device')
            ->name('devices.jobs.store');
    });
});
