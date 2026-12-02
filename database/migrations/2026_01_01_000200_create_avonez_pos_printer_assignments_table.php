<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which printer does a named job, per owner.
 *
 * The application asks for the "kot" printer; this table decides which device
 * and which printer that is, so no printer name is ever hard-coded in a POS
 * screen and a branch can move a role to new hardware without a deploy.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->id();

            $table->string('owner_type');
            $table->string('owner_id');

            /** A key from the "roles" config, such as "receipt", "kot" or "label". */
            $table->string('role');

            $table->foreignId('device_id')->constrained($this->devicesTable())->cascadeOnDelete();

            /**
             * Null leaves the choice to the print server, which picks by printer type:
             * useful for a role that should follow whichever thermal printer is default.
             */
            $table->foreignId('printer_id')->nullable()->constrained($this->printersTable())->nullOnDelete();

            /** Printer type to fall back on when no printer is named. */
            $table->string('type')->nullable();

            $table->unsignedTinyInteger('copies')->default(1);

            $table->timestamps();

            /** One printer per role per owner. */
            $table->unique(['owner_type', 'owner_id', 'role'], 'avonez_pos_printer_assignments_owner_role_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (string) config('avonez-laravel-pos-printer-client.tables.assignments', 'avonez_pos_printer_assignments');
    }

    private function devicesTable(): string
    {
        return (string) config('avonez-laravel-pos-printer-client.tables.devices', 'avonez_pos_printer_devices');
    }

    private function printersTable(): string
    {
        return (string) config('avonez-laravel-pos-printer-client.tables.printers', 'avonez_pos_printers');
    }
};
