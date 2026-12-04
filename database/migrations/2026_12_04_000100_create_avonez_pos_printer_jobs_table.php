<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A local record of every print the package submitted: which station, which
 * printer, which layout, how it ended and who pressed print. The print server
 * keeps no index of its own jobs, and only the application knows the operator.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->id();

            $table->foreignId('device_id')->constrained($this->devicesTable())->cascadeOnDelete();

            /** Kept as text, not a foreign key, so history outlives a printer being unpaired from the list. */
            $table->string('printer')->nullable();
            $table->string('template')->nullable();
            $table->string('role')->nullable();

            $table->string('status')->default('pending');
            $table->unsignedSmallInteger('copies')->default(1);

            /** The id the print server gave the job, which it numbers itself. */
            $table->string('remote_id')->nullable();
            $table->text('error')->nullable();

            /** The operator, as the host application's auth identifier. */
            $table->string('submitted_by')->nullable();
            $table->timestamp('submitted_at')->useCurrent();

            $table->timestamps();

            $table->index(['device_id', 'submitted_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (string) config('avonez-laravel-pos-printer-client.tables.jobs', 'avonez_pos_printer_jobs');
    }

    private function devicesTable(): string
    {
        return (string) config('avonez-laravel-pos-printer-client.tables.devices', 'avonez_pos_printer_devices');
    }
};
