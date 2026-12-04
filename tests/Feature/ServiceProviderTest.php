<?php

declare(strict_types=1);

use AvonezPosPrinterClient\AvonezPosPrinterClient\AvonezPosPrinterClient;
use AvonezPosPrinterClient\AvonezPosPrinterClient\AvonezPosPrinterClientServiceProvider;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Facades\AvonezPosPrinterClient as PrinterFacade;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Models\PrinterDevice;
use AvonezPosPrinterClient\AvonezPosPrinterClient\PrinterConnection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

it('resolves the client as a singleton', function () {
    expect(app(AvonezPosPrinterClient::class))->toBeInstanceOf(AvonezPosPrinterClient::class)
        ->and(app(AvonezPosPrinterClient::class))->toBe(app(AvonezPosPrinterClient::class));
});

it('resolves a connection to the configured server', function () {
    $connection = app(PrinterConnection::class);

    expect($connection)->toBeInstanceOf(PrinterConnection::class)
        ->and($connection->baseUrl)->toBe('http://127.0.0.1:9123');
});

it('gives a fresh connection each time, so a config change is not outlived', function () {
    expect(app(PrinterConnection::class))->not->toBe(app(PrinterConnection::class));
});

it('merges the package config', function () {
    expect(config('avonez-laravel-pos-printer-client.base_url'))->toBe('http://127.0.0.1:9123')
        ->and(config('avonez-laravel-pos-printer-client.health_endpoint'))->toBe('/api/health')
        ->and(config('avonez-laravel-pos-printer-client.api_prefix'))->toBe('/api')
        ->and(config('avonez-laravel-pos-printer-client.timeout'))->toBe(10)
        ->and(config('avonez-laravel-pos-printer-client.routes.prefix'))->toBe('avonez-pos-printer')
        ->and(config('avonez-laravel-pos-printer-client.routes.middleware'))->toBe(['web', 'auth'])
        ->and(config('avonez-laravel-pos-printer-client.tables.devices'))->toBe('avonez_pos_printer_devices');
});

it('lets the host application override the server address', function () {
    config()->set('avonez-laravel-pos-printer-client.base_url', 'http://192.168.1.50:9123');

    expect(app(AvonezPosPrinterClient::class)->connection()->baseUrl)->toBe('http://192.168.1.50:9123');
});

it('checks the configured health endpoint through the facade', function () {
    Http::fake(['http://printer.test/*' => Http::response(['status' => 'ok'])]);

    config()->set('avonez-laravel-pos-printer-client.base_url', 'http://printer.test');

    expect(PrinterFacade::health()->ok)->toBeTrue();

    Http::assertSent(fn ($request): bool => $request->url() === 'http://printer.test/api/health');
});

it('loads the package views', function () {
    expect(view()->exists('avonez-laravel-pos-printer-client::livewire.scan-printer'))->toBeTrue()
        ->and(view()->exists('avonez-laravel-pos-printer-client::livewire.printer-devices'))->toBeTrue();
});

/**
 * Publishing is checked through the provider's registered source-to-target
 * maps rather than by running vendor:publish, because the test suite runs in
 * parallel against one shared Testbench skeleton: a test that published into
 * that skeleton's config or migrations directory and then cleaned up would
 * delete files from under another worker as it booted its application.
 *
 * The maps are what the provider actually declares, so the resource each tag
 * carries and the place it lands are both asserted here, along with the
 * contents of the files being offered.
 */
function publishedBy(string $tag): array
{
    return ServiceProvider::pathsToPublish(AvonezPosPrinterClientServiceProvider::class, $tag);
}

it('offers the config under its own tag', function () {
    $paths = publishedBy('avonez-laravel-pos-printer-client-config');

    expect($paths)->toHaveCount(1)
        ->and(array_key_first($paths))->toEndWith('config/avonez-laravel-pos-printer-client.php')
        ->and(reset($paths))->toBe(config_path('avonez-laravel-pos-printer-client.php'))
        ->and(File::exists((string) array_key_first($paths)))->toBeTrue();
});

it('offers the browser client under the assets tag', function () {
    $paths = publishedBy('avonez-laravel-pos-printer-client-assets');
    $source = (string) array_key_first($paths);

    expect(reset($paths))->toBe(public_path('vendor/avonez-laravel-pos-printer-client'))
        ->and(File::exists($source.'/avonez-pos-printer.js'))->toBeTrue()
        ->and(File::get($source.'/avonez-pos-printer.js'))->toContain('class PosPrinterClient');
});

it('offers the views under the views tag', function () {
    $paths = publishedBy('avonez-laravel-pos-printer-client-views');
    $source = (string) array_key_first($paths);

    expect(reset($paths))->toBe(resource_path('views/vendor/avonez-laravel-pos-printer-client'))
        ->and(File::exists($source.'/livewire/scan-printer.blade.php'))->toBeTrue()
        ->and(File::exists($source.'/livewire/printer-devices.blade.php'))->toBeTrue();
});

it('offers the three migrations under the migrations tag', function () {
    $paths = publishedBy('avonez-laravel-pos-printer-client-migrations');
    $source = (string) array_key_first($paths);

    expect(reset($paths))->toBe(database_path('migrations'))
        ->and(File::files($source))->toHaveCount(5);
});

it('offers every resource under the umbrella tag', function () {
    expect(publishedBy('avonez-laravel-pos-printer-client'))->toHaveCount(4);
});

it('publishes a working config file for real when asked', function () {
    /**
     * One end-to-end vendor:publish, aimed at a directory of this test's own.
     *
     * A provider records its publish targets when it boots, so the config path
     * is redirected first and the provider booted again against it. The real
     * command then runs without writing anywhere another worker reads.
     */
    $original = $this->app->configPath();
    $target = $this->app->basePath('build/publish-'.Str::random(8));

    File::ensureDirectoryExists($target);

    try {
        $this->app->useConfigPath($target);
        (new AvonezPosPrinterClientServiceProvider($this->app))->boot();

        $this->artisan('vendor:publish', [
            '--tag' => 'avonez-laravel-pos-printer-client-config',
            '--force' => true,
        ])->assertSuccessful();

        $published = $target.'/avonez-laravel-pos-printer-client.php';

        expect(File::exists($published))->toBeTrue()
            ->and(require $published)
            ->toHaveKeys(['base_url', 'api_prefix', 'roles', 'routes', 'tables', 'owner', 'livewire']);
    } finally {
        /** Put the recorded targets back, so test order cannot matter. */
        $this->app->useConfigPath($original);
        (new AvonezPosPrinterClientServiceProvider($this->app))->boot();

        File::deleteDirectory($target);
    }
});

it('creates the three tables the package needs', function () {
    expect(Schema::hasTable('avonez_pos_printer_devices'))->toBeTrue()
        ->and(Schema::hasTable('avonez_pos_printers'))->toBeTrue()
        ->and(Schema::hasTable('avonez_pos_printer_assignments'))->toBeTrue()
        ->and(Schema::hasColumns('avonez_pos_printer_devices', [
            'owner_type', 'owner_id', 'name', 'base_url', 'token', 'is_active', 'last_seen_at', 'last_synced_at', 'metadata',
        ]))->toBeTrue()
        ->and(Schema::hasColumns('avonez_pos_printers', [
            'device_id', 'remote_id', 'name', 'type', 'connection_type', 'paper_width_mm', 'is_default', 'is_active',
        ]))->toBeTrue()
        ->and(Schema::hasColumns('avonez_pos_printer_assignments', [
            'owner_type', 'owner_id', 'role', 'device_id', 'printer_id', 'type', 'copies',
        ]))->toBeTrue();
});

it('honours configured table names', function () {
    config()->set('avonez-laravel-pos-printer-client.tables.devices', 'tenant_print_servers');

    expect((new PrinterDevice)->getTable())
        ->toBe('tenant_print_servers');
});
