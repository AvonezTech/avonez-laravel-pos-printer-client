<?php

declare(strict_types=1);

namespace AvonezPosPrinterClient\AvonezPosPrinterClient\Models;

use AvonezPosPrinterClient\AvonezPosPrinterClient\Data\PrinterInfo;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Enums\PrinterConnection;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Enums\PrinterType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * A printer on a paired device, as last reported by that device.
 *
 * A local cache of the print server's own list, kept so the application can
 * render pickers and name printers while off the server's network.
 *
 * @property int $id
 * @property int $device_id
 * @property int $remote_id
 * @property string $name
 * @property PrinterType|null $type
 * @property PrinterConnection|null $connection_type
 * @property int|null $paper_width_mm
 * @property bool $is_default
 * @property bool $is_active
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read PrinterDevice $device
 * @property-read Collection<int, PrinterAssignment> $assignments
 */
class Printer extends Model
{
    protected $guarded = ['id'];

    public function getTable(): string
    {
        return (string) config('avonez-laravel-pos-printer-client.tables.printers', 'avonez_pos_printers');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => PrinterType::class,
            'connection_type' => PrinterConnection::class,
            'remote_id' => 'integer',
            'paper_width_mm' => 'integer',
            'is_default' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<PrinterDevice, $this>
     */
    public function device(): BelongsTo
    {
        return $this->belongsTo(PrinterDevice::class, 'device_id');
    }

    /**
     * @return HasMany<PrinterAssignment, $this>
     */
    public function assignments(): HasMany
    {
        return $this->hasMany(PrinterAssignment::class, 'printer_id');
    }

    /**
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeThermal(Builder $query): Builder
    {
        return $query->where('type', PrinterType::THERMAL_BILL_PRINTER->value);
    }

    public function isThermal(): bool
    {
        return $this->type?->isThermal() ?? false;
    }

    /**
     * The name to send as the "printer" parameter.
     *
     * The print server accepts its own id or a name; the id is sent because a
     * printer can be renamed on the server between syncs.
     */
    public function reference(): string
    {
        return (string) $this->remote_id;
    }

    public function toInfo(): PrinterInfo
    {
        return new PrinterInfo(
            id: $this->remote_id,
            name: $this->name,
            type: $this->type,
            connection: $this->connection_type,
            paperWidthMm: $this->paper_width_mm,
            isDefault: $this->is_default,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toBrowserPayload(): array
    {
        return [
            'id' => $this->id,
            'remote_id' => $this->remote_id,
            'name' => $this->name,
            'type' => $this->type?->value,
            'connection' => $this->connection_type?->value,
            'paper_width_mm' => $this->paper_width_mm,
            'is_default' => $this->is_default,
        ];
    }
}
