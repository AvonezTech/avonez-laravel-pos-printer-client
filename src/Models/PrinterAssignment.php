<?php

declare(strict_types=1);

namespace AvonezPosPrinterClient\AvonezPosPrinterClient\Models;

use AvonezPosPrinterClient\AvonezPosPrinterClient\Enums\PrinterType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

/**
 * The printer that does a named job for one owner.
 *
 * An application asks for a role — "kot", "receipt", "label" — and this decides
 * the device and printer, so no POS screen hard-codes a printer name and a
 * branch can move a role to new hardware without a deploy.
 *
 * @property int $id
 * @property string $owner_type
 * @property string $owner_id
 * @property string $role
 * @property int $device_id
 * @property int|null $printer_id
 * @property PrinterType|null $type
 * @property int $copies
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Model|null $owner
 * @property-read PrinterDevice $device
 * @property-read Printer|null $printer
 */
class PrinterAssignment extends Model
{
    protected $guarded = ['id'];

    public function getTable(): string
    {
        return (string) config('avonez-laravel-pos-printer-client.tables.assignments', 'avonez_pos_printer_assignments');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => PrinterType::class,
            'copies' => 'integer',
        ];
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function owner(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return BelongsTo<PrinterDevice, $this>
     */
    public function device(): BelongsTo
    {
        return $this->belongsTo(PrinterDevice::class, 'device_id');
    }

    /**
     * @return BelongsTo<Printer, $this>
     */
    public function printer(): BelongsTo
    {
        return $this->belongsTo(Printer::class, 'printer_id');
    }

    /**
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeForOwner(Builder $query, Model $owner): Builder
    {
        return $query->where('owner_type', $owner->getMorphClass())
            ->where('owner_id', (string) $owner->getKey());
    }

    /**
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeForRole(Builder $query, string $role): Builder
    {
        return $query->where('role', $role);
    }

    /** The human label from the roles config, falling back to the key. */
    public function label(): string
    {
        /** @var array<string, string> $roles */
        $roles = config('avonez-laravel-pos-printer-client.roles', []);

        return $roles[$this->role] ?? $this->role;
    }

    /**
     * What to send as the "printer" parameter, or null to let the print server
     * choose by type.
     */
    public function printerReference(): ?string
    {
        return $this->printer?->reference();
    }

    /**
     * The arguments this role contributes to a print call.
     *
     * @return array{printer: string|null, type: string|null, copies: int}
     */
    public function printArguments(): array
    {
        return [
            'printer' => $this->printerReference(),
            'type' => $this->type?->value,
            'copies' => $this->copies,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toBrowserPayload(): array
    {
        return [
            'role' => $this->role,
            'label' => $this->label(),
            'device_id' => $this->device_id,
            'printer' => $this->printerReference(),
            'printer_name' => $this->printer?->name,
            'type' => $this->type?->value,
            'copies' => $this->copies,
        ];
    }
}
