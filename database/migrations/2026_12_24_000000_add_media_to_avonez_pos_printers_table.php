<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The paper each printer holds, beyond a POS roll width.
 *
 * The print server reports media per printer type: a roll width for a POS
 * printer, a label size for a label printer, a page size for a laser one. Only
 * the roll width was cached here, so a picker off-network could not tell a
 * 70 x 30 mm label printer from an A4 one. All three are kept now, and which
 * are filled depends on the type.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table($this->table(), function (Blueprint $table): void {
            $table->decimal('label_width_mm', 8, 2)->nullable()->after('paper_width_mm');
            $table->decimal('label_height_mm', 8, 2)->nullable()->after('label_width_mm');
            $table->string('page_size')->nullable()->after('label_height_mm');
        });
    }

    public function down(): void
    {
        Schema::table($this->table(), function (Blueprint $table): void {
            $table->dropColumn(['label_width_mm', 'label_height_mm', 'page_size']);
        });
    }

    private function table(): string
    {
        return (string) config('avonez-laravel-pos-printer-client.tables.printers', 'avonez_pos_printers');
    }
};
