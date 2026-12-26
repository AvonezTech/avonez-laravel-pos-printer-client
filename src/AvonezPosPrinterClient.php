<?php

declare(strict_types=1);

namespace AvonezPosPrinterClient\AvonezPosPrinterClient;

use AvonezPosPrinterClient\AvonezPosPrinterClient\Contracts\ResolvesPrinterOwner;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Data\HealthStatus;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Data\LabelFormat;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Data\LayoutDefinition;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Data\Media;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Data\PrinterInfo;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Data\PrintJob;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Data\TemplateDefinition;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Enums\JobStatus;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Enums\PrinterType;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Exceptions\OwnerNotResolvable;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Exceptions\PosPrinterException;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Exceptions\PrinterRequestFailed;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Models\Printer;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Models\PrinterAssignment;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Models\PrinterDevice;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Support\SetupCode;
use Closure;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use SensitiveParameter;

/**
 * The package's front door: pair print servers, read what belongs to the
 * current owner, and open a connection to one.
 *
 * Two things shape this class.
 *
 * Devices always belong to an owner — a branch, an outlet, an organisation —
 * and only the host application knows which one is current, so an owner
 * resolver is registered at run time and every owner-scoped read goes through
 * it. Nothing here guesses an owner, and nothing falls back to "all devices".
 *
 * The print server answers only on its own local network. Pairing and printing
 * are therefore driven from a terminal's browser, with this class storing what
 * the browser discovered. The server-side connection is still here, and works
 * whenever the application does share that network.
 */
class AvonezPosPrinterClient
{
    /** @var (Closure(): (Model|null))|null */
    protected static ?Closure $ownerResolver = null;

    /**
     * Name the owner of printer devices for the current request.
     *
     * Register once from a service provider:
     *
     *     AvonezPosPrinterClient::resolveOwnerUsing(fn () => auth()->user()?->branch);
     *
     * @param  (Closure(): (Model|null))|null  $resolver
     */
    public static function resolveOwnerUsing(?Closure $resolver): void
    {
        static::$ownerResolver = $resolver;
    }

    /** Forget a registered resolver, chiefly so tests start clean. */
    public static function forgetOwnerResolver(): void
    {
        static::$ownerResolver = null;
    }

    /**
     * The current owner.
     *
     * @throws OwnerNotResolvable when none is configured or the configured one
     *                            returns nothing, rather than silently widening
     *                            a query to another tenant's devices.
     */
    public function owner(): Model
    {
        $owner = $this->resolveOwner();

        if (! $owner instanceof Model) {
            throw static::$ownerResolver === null && $this->configuredResolver() === null
                ? OwnerNotResolvable::unconfigured()
                : OwnerNotResolvable::returnedNothing();
        }

        if (! $owner->exists) {
            throw OwnerNotResolvable::unsaved($owner::class);
        }

        return $owner;
    }

    /** The current owner, or null where its absence is not an error. */
    public function ownerOrNull(): ?Model
    {
        try {
            return $this->owner();
        } catch (OwnerNotResolvable) {
            return null;
        }
    }

    public function hasOwner(): bool
    {
        return $this->ownerOrNull() !== null;
    }

    /**
     * The owner's devices, newest first among equals.
     *
     * @return EloquentCollection<int, PrinterDevice>
     */
    public function devices(?Model $owner = null, bool $onlyActive = true): EloquentCollection
    {
        $query = PrinterDevice::query()
            ->forOwner($owner ?? $this->owner())
            ->with([
                'printers' => fn (Relation $printers): Relation => $printers->where('is_active', true)->orderBy('name'),
                'assignments.printer',
            ])
            ->orderBy('name');

        if ($onlyActive) {
            $query->active();
        }

        return $query->get();
    }

    public function device(int $id, ?Model $owner = null): ?PrinterDevice
    {
        return PrinterDevice::query()
            ->forOwner($owner ?? $this->owner())
            ->with(['printers', 'assignments.printer'])
            ->find($id);
    }

    /** The device a terminal should use when the application names none. */
    public function defaultDevice(?Model $owner = null): ?PrinterDevice
    {
        return $this->devices($owner)->first();
    }

    /**
     * The owner's role assignments, keyed by role.
     *
     * @return EloquentCollection<int, PrinterAssignment>
     */
    public function assignments(?Model $owner = null): EloquentCollection
    {
        return PrinterAssignment::query()
            ->forOwner($owner ?? $this->owner())
            ->with(['device', 'printer'])
            ->get();
    }

    /** Which printer does this named job? */
    public function assignment(string $role, ?Model $owner = null): ?PrinterAssignment
    {
        return PrinterAssignment::query()
            ->forOwner($owner ?? $this->owner())
            ->forRole($role)
            ->with(['device', 'printer'])
            ->first();
    }

    /**
     * Point a role at a printer, replacing any current assignment.
     *
     * The printer must belong to the device, and the device to the owner, so a
     * crafted form cannot attach another tenant's hardware to a role.
     *
     * Naming no printer leaves the choice to the print server, which picks by
     * printer type. That is what $type is for: a role can mean "whichever
     * thermal printer this station calls default" and keep working after the
     * hardware behind it is swapped. A named printer's own type wins, since the
     * server would ignore a type that contradicts it.
     *
     * @throws PosPrinterException
     */
    public function assign(
        string $role,
        PrinterDevice $device,
        Printer|int|null $printer = null,
        int $copies = 1,
        ?Model $owner = null,
        PrinterType|string|null $type = null,
    ): PrinterAssignment {
        $owner ??= $this->owner();

        if ($device->owner_type !== $owner->getMorphClass() || $device->owner_id !== (string) $owner->getKey()) {
            throw new PosPrinterException('That print server belongs to a different owner, so it cannot take this role.');
        }

        $printerId = $printer instanceof Printer ? $printer->getKey() : $printer;

        if ($printerId !== null && ! $device->printers()->whereKey($printerId)->exists()) {
            throw new PosPrinterException('That printer is not on the selected print server.');
        }

        $resolved = $printerId === null ? null : $device->printers()->whereKey($printerId)->first();

        $requestedType = $type instanceof PrinterType ? $type : ($type === null ? null : PrinterType::tryFrom($type));

        /** Only a string can fail to resolve; a PrinterType is already one of them. */
        if (is_string($type) && $requestedType === null) {
            throw new PosPrinterException(sprintf(
                '"%s" is not a printer type the print server knows. Use one of: %s.',
                $type,
                implode(', ', array_column(PrinterType::cases(), 'value')),
            ));
        }

        /** @var PrinterAssignment $assignment */
        $assignment = PrinterAssignment::query()->updateOrCreate(
            [
                'owner_type' => $owner->getMorphClass(),
                'owner_id' => (string) $owner->getKey(),
                'role' => $role,
            ],
            [
                'device_id' => $device->getKey(),
                'printer_id' => $printerId,
                'type' => $resolved instanceof Printer ? $resolved->type : $requestedType,
                'copies' => max(1, min(99, $copies)),
            ],
        );

        return $assignment->load(['device', 'printer']);
    }

    public function unassign(string $role, ?Model $owner = null): bool
    {
        return PrinterAssignment::query()
            ->forOwner($owner ?? $this->owner())
            ->forRole($role)
            ->delete() > 0;
    }

    /**
     * Store a scanned pairing code as a device.
     *
     * Re-scanning the same server updates the stored token instead of adding a
     * second record, which is how a terminal recovers after the server rotates
     * its token.
     *
     * The printer list is supplied by whoever could reach the server — normally
     * the browser that scanned the code — because this process usually cannot.
     *
     * $browserUrl is the address this terminal's browser reached the server on,
     * when it differs from the paired one; a `local` address in the pairing code
     * is used when none is given. Re-pairing without either leaves a stored one.
     *
     * @param  iterable<PrinterInfo|array<string, mixed>>|null  $printers
     */
    public function register(
        #[SensitiveParameter]
        SetupCode|string $code,
        ?string $name = null,
        ?Model $owner = null,
        ?iterable $printers = null,
        ?string $browserUrl = null,
    ): PrinterDevice {
        $code = $code instanceof SetupCode ? $code : SetupCode::parse($code);
        $owner ??= $this->owner();

        /** @var PrinterDevice $device */
        $device = PrinterDevice::query()->firstOrNew([
            'owner_type' => $owner->getMorphClass(),
            'owner_id' => (string) $owner->getKey(),
            'base_url' => $code->baseUrl,
        ]);

        $device->token = $code->token;

        $browserUrl ??= $code->localUrl;

        if ($browserUrl !== null && $browserUrl !== '') {
            $device->browser_url = $browserUrl === $device->base_url ? null : $browserUrl;
        }

        $device->is_active = true;
        $device->last_seen_at = now();

        /**
         * A name given now wins; otherwise a name already chosen is kept, so
         * re-pairing a server does not rename the station an operator labelled.
         */
        if ($name !== null && $name !== '') {
            $device->name = $name;
        } elseif (($device->name ?? '') === '') {
            $device->name = $code->host();
        }

        $device->save();

        if ($printers !== null) {
            $device->syncPrinters($printers);
        }

        return $device->load(['printers', 'assignments.printer']);
    }

    /**
     * Refresh a device's cached printer list from the device itself.
     *
     * Only works from a machine on the print server's network; elsewhere it
     * raises PrinterUnreachable, and the browser should sync instead.
     */
    public function sync(PrinterDevice $device): PrinterDevice
    {
        $device->syncPrinters($device->connection()->printers());

        return $device->load('printers');
    }

    /** A connection to a device, or to the configured fallback server. */
    public function for(?PrinterDevice $device = null): PrinterConnection
    {
        return $device?->connection() ?? $this->connection();
    }

    /** A connection to the server named in config, for single-server setups. */
    public function connection(?string $baseUrl = null, #[SensitiveParameter] ?string $token = null): PrinterConnection
    {
        /** @var array<string, mixed> $config */
        $config = config('avonez-laravel-pos-printer-client', []);

        return new PrinterConnection(
            baseUrl: SetupCode::normalizeUrl($baseUrl ?? (string) ($config['base_url'] ?? '')),
            token: $token ?? (is_string($config['token'] ?? null) ? $config['token'] : null),
            apiPrefix: (string) ($config['api_prefix'] ?? '/api'),
            timeout: (int) ($config['timeout'] ?? 10),
            connectTimeout: (int) ($config['connect_timeout'] ?? 3),
            retries: (int) ($config['retries'] ?? 0),
            retryDelay: (int) ($config['retry_delay'] ?? 100),
        );
    }

    /** The connection for a role's device, ready to print that role's job. */
    public function forRole(string $role, ?Model $owner = null): ?PrinterConnection
    {
        return $this->assignment($role, $owner)?->device->connection();
    }

    /**
     * Print a predefined layout on whichever printer holds a role.
     *
     * Server-side, so it needs the print server's network; a browser does the
     * same thing through the published JavaScript client.
     *
     * @param  array<string, mixed>  $attributes
     * @param  Media|null  $media  Paper for this job only, such as a 58mm roll
     *                             in a printer otherwise loaded with 80mm, or
     *                             the label sheet a run starts on.
     *
     * @throws PosPrinterException when the role has no printer assigned.
     */
    public function printTemplateFor(
        string $role,
        string $template,
        array $attributes = [],
        ?Model $owner = null,
        ?Media $media = null,
    ): PrintJob {
        $assignment = $this->assignment($role, $owner);

        if (! $assignment instanceof PrinterAssignment) {
            throw new PosPrinterException(sprintf(
                'No printer is assigned to the "%s" role. Assign one on the printer settings screen.',
                $role,
            ));
        }

        $arguments = $assignment->printArguments();

        try {
            $job = $assignment->device->connection()->templatePrint(
                key: $template,
                attributes: $attributes,
                printer: $arguments['printer'],
                type: $arguments['type'],
                copies: $arguments['copies'],
                media: $media,
            );
        } catch (PrinterRequestFailed $e) {
            $assignment->device->recordJob([
                'printer' => $arguments['printer'],
                'template' => $template,
                'role' => $role,
                'status' => JobStatus::FAILED,
                'copies' => $arguments['copies'],
                'error' => $e->getMessage(),
                'submitted_by' => $this->operatorId(),
            ]);

            throw $e;
        }

        $assignment->device->recordPrintJob($job, $template, $role, $this->operatorId());

        return $job;
    }

    /**
     * One layout's definition: the attributes it declares, its item keys and
     * its page. Cached per print server for templates.cache_ttl, which a
     * layout corrected on a running server may outlast: pass $refresh, or call
     * forgetTemplate(), when the application knows one changed.
     *
     * @throws PosPrinterException
     */
    public function template(string $key, ?PrinterDevice $device = null, bool $refresh = false): TemplateDefinition
    {
        $device ??= $this->defaultDevice();

        return $this->for($device)->cachedTemplate($key, $refresh);
    }

    /**
     * Drop one cached layout definition for a print server, or all of them, so
     * the next read goes back to the server instead of waiting out the TTL.
     *
     * @throws PosPrinterException
     */
    public function forgetTemplate(?string $key = null, ?PrinterDevice $device = null): void
    {
        $this->for($device ?? $this->defaultDevice())->forgetTemplate($key);
    }

    /**
     * Every layout a print server holds as stored data, turned off and hidden
     * ones included — the management view, not the printable list.
     *
     * Server-side, so it needs the print server's network.
     *
     * @return list<LayoutDefinition>
     */
    public function layouts(?PrinterDevice $device = null): array
    {
        return $this->for($device ?? $this->defaultDevice())->layouts();
    }

    /**
     * One layout and its whole definition document.
     *
     * Writing one back names its server outright, so saveLayout(),
     * setLayoutState(), deleteLayout() and the import and export calls live on
     * the connection: AvonezPosPrinterClient::for($device)->saveLayout(...).
     */
    public function layout(string $key, ?PrinterDevice $device = null): LayoutDefinition
    {
        return $this->for($device ?? $this->defaultDevice())->layout($key);
    }

    /**
     * The label sheet formats a print server has configured, for printing a
     * grid of labels on a laser printer.
     *
     * Server-side, so it needs the print server's network; a browser reads the
     * same list through the published JavaScript client.
     *
     * @return list<LabelFormat>
     */
    public function labelFormats(?PrinterDevice $device = null): array
    {
        return $this->for($device ?? $this->defaultDevice())->labelFormats();
    }

    protected function operatorId(): ?string
    {
        $id = auth()->id();

        return $id === null ? null : (string) $id;
    }

    /** The configured fallback server's health, as the README's first example. */
    public function health(): HealthStatus
    {
        return $this->connection()->health(
            (string) config('avonez-laravel-pos-printer-client.health_endpoint', '/api/health'),
        );
    }

    /**
     * The payload the browser needs to talk to this owner's print servers.
     *
     * Carries tokens, so this is only ever returned through the package's
     * authenticated endpoint.
     *
     * @return array{devices: array<int, array<string, mixed>>, roles: array<string, string>}
     */
    public function browserPayload(?Model $owner = null): array
    {
        /** @var array<string, string> $roles */
        $roles = config('avonez-laravel-pos-printer-client.roles', []);

        return [
            'devices' => $this->devices($owner)
                ->map(static fn (PrinterDevice $device): array => $device->toBrowserPayload())
                ->values()
                ->all(),
            'roles' => $roles,
        ];
    }

    /**
     * The named roles an application can assign, as key => label.
     *
     * @return array<string, string>
     */
    public function roles(): array
    {
        /** @var array<string, string> $roles */
        $roles = config('avonez-laravel-pos-printer-client.roles', []);

        return $roles;
    }

    protected function resolveOwner(): ?Model
    {
        if (static::$ownerResolver instanceof Closure) {
            return (static::$ownerResolver)();
        }

        $configured = $this->configuredResolver();

        if ($configured === null) {
            return null;
        }

        $resolver = app($configured);

        if (! $resolver instanceof ResolvesPrinterOwner) {
            throw OwnerNotResolvable::invalidResolver($configured);
        }

        return $resolver->resolvePrinterOwner();
    }

    /**
     * @return class-string|null
     */
    protected function configuredResolver(): ?string
    {
        $configured = config('avonez-laravel-pos-printer-client.owner.resolver');

        if (! is_string($configured) || $configured === '') {
            return null;
        }

        if (! class_exists($configured)) {
            throw OwnerNotResolvable::invalidResolver($configured);
        }

        return $configured;
    }
}
