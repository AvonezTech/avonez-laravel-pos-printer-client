<?php

declare(strict_types=1);

namespace AvonezPosPrinterClient\AvonezPosPrinterClient\Models;

use AvonezPosPrinterClient\AvonezPosPrinterClient\Data\Media;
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
 * @property float|null $label_width_mm
 * @property float|null $label_height_mm
 * @property string|null $page_size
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
            'label_width_mm' => 'float',
            'label_height_mm' => 'float',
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
     * Roll and label hardware, which prints a bitmap.
     *
     * Matches every spelling of the type, because the print server renamed
     * these and a printer synced before the rename still reads back as
     * "thermal_bill_printer".
     *
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeThermal(Builder $query): Builder
    {
        return $query->whereIn('type', PrinterType::valuesFor(PrinterType::POS, PrinterType::LABEL));
    }

    /**
     * Receipt printers at a till, the only ones a pos/* layout reaches.
     *
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeReceipt(Builder $query): Builder
    {
        return $query->whereIn('type', PrinterType::valuesFor(PrinterType::POS));
    }

    /**
     * Label hardware, the only printers a label/* layout reaches.
     *
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeLabel(Builder $query): Builder
    {
        return $query->whereIn('type', PrinterType::valuesFor(PrinterType::LABEL));
    }

    /**
     * Sheet printers, the only ones an a4/* layout reaches.
     *
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeDocument(Builder $query): Builder
    {
        return $query->whereIn('type', PrinterType::valuesFor(PrinterType::LASER));
    }

    public function isThermal(): bool
    {
        return $this->type?->isThermal() ?? false;
    }

    public function isReceipt(): bool
    {
        return $this->type?->isReceipt() ?? false;
    }

    public function isLabel(): bool
    {
        return $this->type?->isLabel() ?? false;
    }

    public function isDocument(): bool
    {
        return $this->type?->isDocument() ?? false;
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
            labelWidthMm: $this->label_width_mm,
            labelHeightMm: $this->label_height_mm,
            pageSize: $this->page_size,
        );
    }

    /** The paper this printer was last reported to hold, as a media override. */
    public function media(): ?Media
    {
        return $this->toInfo()->media();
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
            'label_width_mm' => $this->label_width_mm,
            'label_height_mm' => $this->label_height_mm,
            'page_size' => $this->page_size,
            'is_default' => $this->is_default,
        ];
    }
}
