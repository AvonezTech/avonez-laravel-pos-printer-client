<?php

declare(strict_types=1);

namespace AvonezPosPrinterClient\AvonezPosPrinterClient;

use AvonezPosPrinterClient\AvonezPosPrinterClient\Livewire\PrinterDevices;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Livewire\ScanPrinter;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;

class AvonezPosPrinterClientServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/avonez-laravel-pos-printer-client.php', 'avonez-laravel-pos-printer-client');

        $this->app->singleton(AvonezPosPrinterClient::class);

        /**
         * A connection to the server named in config, for single-server
         * installations that just want to inject one. Not shared: a resolved
         * connection holds a base URL, so sharing it would outlive a config
         * change in a long-running worker.
         */
        $this->app->bind(PrinterConnection::class, fn (): PrinterConnection => $this->app
            ->make(AvonezPosPrinterClient::class)
            ->connection());
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/../routes/avonez-laravel-pos-printer-client.php');

        $this->loadViewsFrom(__DIR__.'/../resources/views', 'avonez-laravel-pos-printer-client');

        $this->registerLivewireComponents();

        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->publishes([
            __DIR__.'/../config/avonez-laravel-pos-printer-client.php' => config_path('avonez-laravel-pos-printer-client.php'),
        ], ['avonez-laravel-pos-printer-client', 'avonez-laravel-pos-printer-client-config']);

        $this->publishes([
            __DIR__.'/../resources/views' => resource_path('views/vendor/avonez-laravel-pos-printer-client'),
        ], ['avonez-laravel-pos-printer-client', 'avonez-laravel-pos-printer-client-views']);

        $this->publishes([
            __DIR__.'/../public' => public_path('vendor/avonez-laravel-pos-printer-client'),
        ], ['avonez-laravel-pos-printer-client', 'avonez-laravel-pos-printer-client-assets']);

        $this->publishesMigrations([
            __DIR__.'/../database/migrations' => database_path('migrations'),
        ], ['avonez-laravel-pos-printer-client', 'avonez-laravel-pos-printer-client-migrations']);
    }

    /**
     * Register the pairing and management components under configurable
     * aliases, so an application can register its own in their place.
     */
    protected function registerLivewireComponents(): void
    {
        /** @var array<string, mixed> $livewire */
        $livewire = (array) config('avonez-laravel-pos-printer-client.livewire', []);

        if (($livewire['enabled'] ?? true) === false || ! class_exists(Livewire::class)) {
            return;
        }

        /** @var array<string, string> $aliases */
        $aliases = (array) ($livewire['components'] ?? []);

        foreach ([ScanPrinter::class, PrinterDevices::class] as $component) {
            $key = $component === ScanPrinter::class ? 'scan-printer' : 'printer-devices';
            $alias = $aliases[$key] ?? 'avonez-pos-printer.'.$key;

            Livewire::component($alias, $component);
        }
    }
}
