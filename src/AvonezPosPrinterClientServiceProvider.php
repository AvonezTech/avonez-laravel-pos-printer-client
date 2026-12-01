<?php

declare(strict_types=1);

namespace AvonezPosPrinterClient\AvonezPosPrinterClient;

use Illuminate\Support\ServiceProvider;

class AvonezPosPrinterClientServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/avonez-laravel-pos-printer-client.php', 'avonez-laravel-pos-printer-client');

        $this->app->singleton(AvonezPosPrinterClient::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/../routes/avonez-laravel-pos-printer-client.php');

        $this->loadViewsFrom(__DIR__.'/../resources/views', 'avonez-laravel-pos-printer-client');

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
}
