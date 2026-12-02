<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The printers a paired device reports, cached locally.
 *
 * Cached because the print server is only reachable from its own network: the
 * application still has to render printer pickers, remember role assignments
 * and name printers in reports from off-network. The browser refreshes this
 * list whenever a terminal connects.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->id();

            $table->foreignId('device_id')->constrained($this->devicesTable())->cascadeOnDelete();

            /** The id on the print server, which numbers its own printers from one. */
            $table->unsignedBigInteger('remote_id');

            $table->string('name');
            $table->string('type')->nullable();

            /**
             * Named connection_type, not connection: Eloquent's own $connection
             * property holds the database connection name, so a "connection"
             * attribute would be shadowed by it and read back as "mysql".
             */
            $table->string('connection_type')->nullable();
            $table->unsignedSmallInteger('paper_width_mm')->nullable();
            $table->boolean('is_default')->default(false);

            /** False once a sync no longer finds it, keeping assignments intact. */
            $table->boolean('is_active')->default(true);

            $table->timestamps();

            $table->unique(['device_id', 'remote_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (string) config('avonez-laravel-pos-printer-client.tables.printers', 'avonez_pos_printers');
    }

    private function devicesTable(): string
    {
        return (string) config('avonez-laravel-pos-printer-client.tables.devices', 'avonez_pos_printer_devices');
    }
};
