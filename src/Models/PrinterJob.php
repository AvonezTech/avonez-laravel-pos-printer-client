<?php

declare(strict_types=1);

namespace AvonezPosPrinterClient\AvonezPosPrinterClient\Models;

use AvonezPosPrinterClient\AvonezPosPrinterClient\Enums\JobStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One print the package submitted, as the application remembers it.
 *
 * Written from the browser, which is what actually submits a job, and from
 * server-side printing; the print server keeps its own record of jobs but
 * offers no way to list them, and does not know who pressed print.
 *
 * @property int $id
 * @property int $device_id
 * @property string|null $printer
 * @property string|null $template
 * @property string|null $role
 * @property JobStatus $status
 * @property int $copies
 * @property string|null $remote_id
 * @property string|null $error
 * @property string|null $submitted_by
 * @property Carbon $submitted_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read PrinterDevice $device
 */
class PrinterJob extends Model
{
    protected $guarded = ['id'];

    public function getTable(): string
    {
        return (string) config('avonez-laravel-pos-printer-client.tables.jobs', 'avonez_pos_printer_jobs');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => JobStatus::class,
            'copies' => 'integer',
            'submitted_at' => 'datetime',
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
     * @return array<string, mixed>
     */
    public function toBrowserPayload(): array
    {
        return [
            'id' => $this->id,
            'printer' => $this->printer,
            'template' => $this->template,
            'role' => $this->role,
            'status' => $this->status->value,
            'copies' => $this->copies,
            'remote_id' => $this->remote_id,
            'error' => $this->error,
            'submitted_by' => $this->submitted_by,
            'submitted_at' => $this->submitted_at->toIso8601String(),
        ];
    }
}
