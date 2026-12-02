<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A paired print server: where it is on the local network, and the token it
 * issued when a terminal scanned its QR code.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->id();

            /**
             * Every device belongs to an owner the host application supplies at run
             * time, such as a branch or an organisation. Stored as strings rather
             * than morphs() so the owning model is free to key on an integer, a UUID
             * or a ULID.
             */
            $table->string('owner_type');
            $table->string('owner_id');

            $table->string('name');
            $table->string('base_url');

            /** Encrypted at rest: it is a bearer token for a printer that prints money. */
            $table->text('token');

            $table->boolean('is_active')->default(true);

            /** When the server last answered, so a dead till is visible without polling. */
            $table->timestamp('last_seen_at')->nullable();

            /** When its printer list was last pulled in. */
            $table->timestamp('last_synced_at')->nullable();

            $table->json('metadata')->nullable();

            $table->timestamps();

            $table->index(['owner_type', 'owner_id']);

            /** One record per server per owner, so re-scanning updates instead of duplicating. */
            $table->unique(['owner_type', 'owner_id', 'base_url'], 'avonez_pos_printer_devices_owner_url_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (string) config('avonez-laravel-pos-printer-client.tables.devices', 'avonez_pos_printer_devices');
    }
};
