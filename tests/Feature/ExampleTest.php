<?php

declare(strict_types=1);

use AvonezPosPrinterClient\AvonezPosPrinterClient\AvonezPosPrinterClient;

it('resolves the singleton', function () {
    expect(app(AvonezPosPrinterClient::class))->toBeInstanceOf(AvonezPosPrinterClient::class);
});

it('returns the same instance from the container', function () {
    expect(app(AvonezPosPrinterClient::class))->toBe(app(AvonezPosPrinterClient::class));
});

it('merges the package config', function () {
    expect(config('avonez-laravel-pos-printer-client.placeholder'))->toBe('default');
});

it('loads the package views', function () {
    expect(view()->exists('avonez-laravel-pos-printer-client::placeholder'))->toBeTrue();
});
