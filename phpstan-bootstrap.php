<?php

declare(strict_types=1);

use AvonezPosPrinterClient\AvonezPosPrinterClient\AvonezPosPrinterClientServiceProvider;
use Illuminate\Container\Container;
use Illuminate\Contracts\Foundation\Application;

/**
 * Larastan checks a view('...') argument by asking a booted Laravel
 * application whether that view exists. For a package it boots a bare
 * Testbench application, which does not load this package, so the view
 * namespace the service provider registers with loadViewsFrom is unknown and
 * every one of the package's own views looks missing.
 *
 * Registering the provider here tells the analyser exactly what is true at
 * run time. Guarded, because the bootstrap order is not ours to rely on: if
 * the application is not up yet, there is nothing to register against.
 */
$app = Container::getInstance();

if ($app instanceof Application && ! $app->providerIsLoaded(AvonezPosPrinterClientServiceProvider::class)) {
    $app->register(AvonezPosPrinterClientServiceProvider::class);
}
