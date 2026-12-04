<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The address this terminal's browser reaches the print server on, when that
 * differs from the one it was paired with: base_url keeps what the pairing code
 * carried, because that is what other terminals on the network use. Null means
 * "derive it".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table($this->table(), function (Blueprint $table): void {
            $table->string('browser_url')->nullable()->after('base_url');
        });
    }

    public function down(): void
    {
        Schema::table($this->table(), function (Blueprint $table): void {
            $table->dropColumn('browser_url');
        });
    }

    private function table(): string
    {
        return (string) config('avonez-laravel-pos-printer-client.tables.devices', 'avonez_pos_printer_devices');
    }
};
