<?php

declare(strict_types=1);

namespace AvonezPosPrinterClient\AvonezPosPrinterClient\Models;

use AvonezPosPrinterClient\AvonezPosPrinterClient\Data\PrinterInfo;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Data\PrintJob;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Enums\JobStatus;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Exceptions\InvalidSetupCode;
use AvonezPosPrinterClient\AvonezPosPrinterClient\PrinterConnection;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Support\BrowserAddress;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Support\SetupCode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * A paired print server.
 *
 * Created by scanning the QR code on the server's pairing screen, which carries
 * its address on the local network and the token to send. Both are stored here,
 * the token encrypted, and handed to a terminal's browser on request because
 * the browser is what can actually reach the server.
 *
 * @property int $id
 * @property string $owner_type
 * @property string $owner_id
 * @property string $name
 * @property string $base_url
 * @property string|null $browser_url
 * @property string $token
 * @property bool $is_active
 * @property Carbon|null $last_seen_at
 * @property Carbon|null $last_synced_at
 * @property array<string, mixed>|null $metadata
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Model|null $owner
 * @property-read Collection<int, Printer> $printers
 * @property-read Collection<int, PrinterAssignment> $assignments
 * @property-read Collection<int, PrinterJob> $jobs
 * @property-read string $host
 */
class PrinterDevice extends Model
{
    protected $guarded = ['id'];

    public function getTable(): string
    {
        return (string) config('avonez-laravel-pos-printer-client.tables.devices', 'avonez_pos_printer_devices');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'token' => 'encrypted',
            'is_active' => 'boolean',
            'last_seen_at' => 'datetime',
            'last_synced_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    /**
     * The branch, outlet or organisation this device belongs to.
     *
     * @return MorphTo<Model, $this>
     */
    public function owner(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return HasMany<Printer, $this>
     */
    public function printers(): HasMany
    {
        return $this->hasMany(Printer::class, 'device_id');
    }

    /**
     * @return HasMany<PrinterAssignment, $this>
     */
    public function assignments(): HasMany
    {
        return $this->hasMany(PrinterAssignment::class, 'device_id');
    }

    /**
     * Prints submitted to this device, newest first.
     *
     * @return HasMany<PrinterJob, $this>
     */
    public function jobs(): HasMany
    {
        return $this->hasMany(PrinterJob::class, 'device_id')->latest('submitted_at')->latest('id');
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
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * Keep one base URL per server, however the scanned code was spelled.
     *
     * @return Attribute<string, string>
     */
    protected function baseUrl(): Attribute
    {
        return Attribute::make(
            set: fn (string $value): string => SetupCode::normalizeUrl($value),
        );
    }

    /**
     * The address this terminal's browser reaches the server on, when it is not
     * the paired one. Null (or blank) means "derive it".
     *
     * @return Attribute<string|null, string|null>
     */
    protected function browserUrl(): Attribute
    {
        return Attribute::make(
            set: static fn (?string $value): ?string => $value === null || trim($value) === ''
                ? null
                : SetupCode::normalizeUrl($value),
        );
    }

    /**
     * The addresses a browser should try, in order: browser_url, then loopback
     * aliases on the paired port, then base_url. On a secure page the ones the
     * browser will actually allow come first, matching addressesFor() in the
     * bundled JavaScript client.
     *
     * @return list<string>
     */
    public function browserUrls(bool $pageIsSecure = true): array
    {
        return BrowserAddress::candidates($this->base_url, $this->browser_url, $pageIsSecure);
    }

    /**
     * The host and port an operator recognises, for display.
     *
     * @return Attribute<string, never>
     */
    protected function host(): Attribute
    {
        return Attribute::make(
            get: fn (): string => $this->setupCode()->host(),
        );
    }

    /** A client bound to this device's address and token. */
    public function connection(): PrinterConnection
    {
        /** @var array<string, mixed> $config */
        $config = config('avonez-laravel-pos-printer-client', []);

        return new PrinterConnection(
            baseUrl: $this->base_url,
            token: $this->token,
            apiPrefix: (string) ($config['api_prefix'] ?? '/api'),
            timeout: (int) ($config['timeout'] ?? 10),
            connectTimeout: (int) ($config['connect_timeout'] ?? 3),
            retries: (int) ($config['retries'] ?? 0),
            retryDelay: (int) ($config['retry_delay'] ?? 100),
        );
    }

    /** This device as a pairing code, for re-issuing one to another terminal. */
    public function setupCode(): SetupCode
    {
        return new SetupCode($this->base_url, $this->token);
    }

    /**
     * Replace the cached printer list with what the device reports.
     *
     * Printers that disappeared are deactivated rather than deleted, so a role
     * assignment survives a printer being switched off and switched back on.
     *
     * @param  iterable<PrinterInfo|array<string, mixed>>  $printers
     * @return Collection<int, Printer>
     */
    public function syncPrinters(iterable $printers): Collection
    {
        $seen = [];

        foreach ($printers as $printer) {
            $info = $printer instanceof PrinterInfo ? $printer : PrinterInfo::fromArray($printer);

            if ($info->id === 0 || $info->name === '') {
                continue;
            }

            $this->printers()->updateOrCreate(
                ['remote_id' => $info->id],
                [
                    'name' => $info->name,
                    'type' => $info->type?->value,
                    'connection_type' => $info->connection?->value,
                    'paper_width_mm' => $info->paperWidthMm,
                    'label_width_mm' => $info->labelWidthMm,
                    'label_height_mm' => $info->labelHeightMm,
                    'page_size' => $info->pageSize,
                    'is_default' => $info->isDefault,
                    'is_active' => true,
                ],
            );

            $seen[] = $info->id;
        }

        $this->printers()->whereNotIn('remote_id', $seen === [] ? [0] : $seen)->update(['is_active' => false]);

        $this->forceFill(['last_synced_at' => now(), 'last_seen_at' => now()])->save();

        return $this->printers()->where('is_active', true)->orderBy('name')->get();
    }

    /**
     * Remember a print this device was sent.
     *
     * @param  array<string, mixed>  $attributes  printer, template, role, status, copies, remote_id, error, submitted_by, submitted_at
     */
    public function recordJob(array $attributes): PrinterJob
    {
        $status = $attributes['status'] ?? null;
        $status = $status instanceof JobStatus ? $status : (is_string($status) ? JobStatus::tryFrom($status) : null);

        /** @var PrinterJob $job */
        $job = $this->jobs()->create([
            ...array_intersect_key($attributes, array_flip([
                'printer', 'template', 'role', 'copies', 'remote_id', 'error', 'submitted_by', 'submitted_at',
            ])),
            'status' => ($status ?? JobStatus::PENDING)->value,
            'submitted_at' => $attributes['submitted_at'] ?? now(),
        ]);

        return $job;
    }

    /** Remember a job the print server answered with, from a server-side print. */
    public function recordPrintJob(PrintJob $job, ?string $template = null, ?string $role = null, string|int|null $submittedBy = null): PrinterJob
    {
        return $this->recordJob([
            'printer' => $job->printerName,
            'template' => $template,
            'role' => $role,
            'status' => $job->status,
            'copies' => $job->copies,
            'remote_id' => (string) $job->id,
            'error' => $job->error,
            'submitted_by' => $submittedBy === null ? null : (string) $submittedBy,
        ]);
    }

    /** Note that the device answered, without touching updated_at semantics elsewhere. */
    public function markSeen(): void
    {
        $this->forceFill(['last_seen_at' => now()])->save();
    }

    /** The printer the device reports as its default, when it named one. */
    public function defaultPrinter(): ?Printer
    {
        return $this->printers()->where('is_active', true)->orderByDesc('is_default')->orderBy('name')->first();
    }

    /** Whether the device has answered recently enough to be presumed online. */
    public function seenWithin(int $seconds = 300): bool
    {
        return $this->last_seen_at !== null && $this->last_seen_at->gt(now()->subSeconds($seconds));
    }

    /**
     * How the browser is told to reach this device.
     *
     * Includes the token, which the browser must send to the print server, so
     * only ever return this through the package's authenticated endpoint.
     *
     * @return array{id: int, name: string, url: string, browser_url: string|null, urls: list<string>, token: string, printers: array<int, array<string, mixed>>, roles: array<string, mixed>}
     */
    public function toBrowserPayload(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'url' => $this->base_url,
            'browser_url' => $this->browser_url,
            'urls' => $this->browserUrls(),
            'token' => $this->token,
            'printers' => $this->printers->where('is_active', true)
                ->map(static fn (Printer $printer): array => $printer->toBrowserPayload())
                ->values()
                ->all(),
            'roles' => $this->assignments
                ->mapWithKeys(static fn (PrinterAssignment $assignment): array => [
                    $assignment->role => $assignment->toBrowserPayload(),
                ])
                ->all(),
        ];
    }

    /**
     * @throws InvalidSetupCode
     */
    public static function fromSetupCode(SetupCode|string $code, Model $owner, ?string $name = null): self
    {
        $code = $code instanceof SetupCode ? $code : SetupCode::parse($code);

        $device = new self;
        $device->owner_type = $owner->getMorphClass();
        $device->owner_id = (string) $owner->getKey();
        $device->base_url = $code->baseUrl;
        $device->token = $code->token;
        $device->name = $name ?? $code->host();

        return $device;
    }
}
