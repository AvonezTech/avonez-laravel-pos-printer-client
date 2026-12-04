<?php

declare(strict_types=1);

namespace AvonezPosPrinterClient\AvonezPosPrinterClient\Tests;

use AvonezPosPrinterClient\AvonezPosPrinterClient\AvonezPosPrinterClient;
use AvonezPosPrinterClient\AvonezPosPrinterClient\AvonezPosPrinterClientServiceProvider;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Tests\Fixtures\Branch;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Livewire\LivewireServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        /** Static, so one test's resolver must not reach the next. */
        AvonezPosPrinterClient::forgetOwnerResolver();

        parent::tearDown();
    }

    protected function getPackageProviders($app): array
    {
        return [
            LivewireServiceProvider::class,
            AvonezPosPrinterClientServiceProvider::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        /** The device token is encrypted at rest, so the test app needs a key. */
        $app['config']->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
        $app['config']->set('database.default', 'testing');
        $app['config']->set('cache.default', 'array');

        /**
         * SQLite ignores foreign keys unless asked, and the migrations lean on
         * ON DELETE CASCADE to clear a device's printers and roles. Without
         * this the tests would pass over schema the package relies on.
         */
        $app['config']->set('database.connections.testing.foreign_key_constraints', true);
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        /** The owning entity belongs to the host application, so tests supply one. */
        Schema::create('branches', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });
    }

    /** A saved owner, plus the resolver that makes it current. */
    protected function branch(string $name = 'Main branch'): Branch
    {
        /** @var Branch $branch */
        $branch = Branch::query()->create(['name' => $name]);

        AvonezPosPrinterClient::resolveOwnerUsing(fn (): Branch => $branch);

        return $branch;
    }
}
