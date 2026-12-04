<?php

declare(strict_types=1);

namespace AvonezPosPrinterClient\AvonezPosPrinterClient\Livewire;

use AvonezPosPrinterClient\AvonezPosPrinterClient\AvonezPosPrinterClient;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Enums\PrinterType;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Exceptions\InvalidSetupCode;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Exceptions\OwnerNotResolvable;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Exceptions\PosPrinterException;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Models\PrinterAssignment;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Models\PrinterDevice;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Manage the print servers an owner has paired, and decide which printer does
 * which named job.
 *
 * Reads and writes only within the current owner, which the host application
 * supplies at run time. Every device id arriving from the browser is looked up
 * through that owner, so a crafted request cannot reach another branch's
 * hardware.
 */
class PrinterDevices extends Component
{
    /**
     * Role being edited, as key => [device_id, printer_id, copies].
     *
     * @var array<string, array<string, mixed>>
     */
    public array $assignments = [];

    public string $status = '';

    public string $error = '';

    public function mount(): void
    {
        $this->loadAssignments();
    }

    #[On('avonez-printer-paired')]
    public function refreshDevices(): void
    {
        $this->loadAssignments();
    }

    /**
     * Point a role at a printer.
     */
    public function assign(string $role): void
    {
        $this->status = '';
        $this->error = '';

        if (! array_key_exists($role, $this->roles())) {
            $this->error = 'That is not a printer role this application defines.';

            return;
        }

        $selection = $this->assignments[$role] ?? [];

        $validator = Validator::make($selection, [
            'device_id' => ['required', 'integer'],
            'printer_id' => ['nullable', 'integer'],
            'copies' => ['nullable', 'integer', 'min:1', 'max:99'],
            'type' => ['nullable', Rule::enum(PrinterType::class)],
        ]);

        if ($validator->fails()) {
            $this->error = 'Choose a print server before saving this role.';

            return;
        }

        $valid = $validator->validated();
        $device = $this->findDevice((int) $valid['device_id']);

        if (! $device instanceof PrinterDevice) {
            $this->error = 'That print server is not paired with this account.';

            return;
        }

        try {
            $assignment = app(AvonezPosPrinterClient::class)->assign(
                role: $role,
                device: $device,
                printer: isset($valid['printer_id']) ? (int) $valid['printer_id'] : null,
                copies: (int) ($valid['copies'] ?? 1),
                type: is_string($valid['type'] ?? null) ? $valid['type'] : null,
            );
        } catch (PosPrinterException $e) {
            $this->error = $e->getMessage();

            return;
        }

        $this->status = sprintf(
            '%s now prints on %s.',
            $assignment->label(),
            $assignment->printer_id === null
                ? $device->name.', chosen by the print server'
                : $assignment->printer->name,
        );

        $this->loadAssignments();
    }

    public function unassign(string $role): void
    {
        $this->status = '';
        $this->error = '';

        if (! array_key_exists($role, $this->roles())) {
            return;
        }

        app(AvonezPosPrinterClient::class)->unassign($role);

        unset($this->assignments[$role]);

        $this->status = 'Role cleared.';
        $this->loadAssignments();
    }

    /**
     * Store the printer list the browser just read from a device.
     *
     * The browser does the reading because it is the side that can reach the
     * print server.
     *
     * @param  array<int, array<string, mixed>>  $printers
     */
    public function syncPrinters(int $deviceId, array $printers): void
    {
        $this->status = '';
        $this->error = '';

        $device = $this->findDevice($deviceId);

        if (! $device instanceof PrinterDevice) {
            $this->error = 'That print server is not paired with this account.';

            return;
        }

        $validator = Validator::make(['printers' => $printers], [
            'printers' => ['array', 'max:200'],
            'printers.*.id' => ['required', 'integer', 'min:1'],
            'printers.*.name' => ['required', 'string', 'max:255'],
            'printers.*.type' => ['nullable', 'string', 'max:64'],
            'printers.*.connection' => ['nullable', 'string', 'max:64'],
            'printers.*.paper_width_mm' => ['nullable', 'integer', 'min:1', 'max:2000'],
            'printers.*.is_default' => ['nullable', 'boolean'],
        ]);

        if ($validator->fails()) {
            $this->error = 'The printer list from that print server could not be read.';

            return;
        }

        $printers = $device->syncPrinters($printers);

        $this->status = sprintf('%s reported %d printer%s.', $device->name, $printers->count(), $printers->count() === 1 ? '' : 's');
    }

    /** Note that a device answered, from a browser that could reach it. */
    public function markSeen(int $deviceId): void
    {
        $this->findDevice($deviceId)?->markSeen();
    }

    public function rename(int $deviceId, string $name): void
    {
        $this->status = '';
        $this->error = '';

        $name = trim($name);
        $device = $this->findDevice($deviceId);

        if (! $device instanceof PrinterDevice || $name === '' || mb_strlen($name) > 255) {
            $this->error = 'Give the print server a name of up to 255 characters.';

            return;
        }

        $device->forceFill(['name' => $name])->save();

        $this->status = 'Renamed.';
    }

    /**
     * Record the address this terminal's browser reaches the server on, or
     * clear it (blank) to derive one again. The paired base_url is untouched.
     */
    public function setBrowserUrl(int $deviceId, string $url): void
    {
        $this->status = '';
        $this->error = '';

        $device = $this->findDevice($deviceId);

        if (! $device instanceof PrinterDevice) {
            return;
        }

        try {
            $device->browser_url = trim($url) === '' ? null : trim($url);
        } catch (InvalidSetupCode) {
            $this->error = 'Enter a full address such as http://localhost:9123.';

            return;
        }

        $device->save();

        $this->status = $device->browser_url === null ? 'This terminal will work out the address itself.' : 'Browser address saved.';
    }

    public function toggleActive(int $deviceId): void
    {
        $this->status = '';
        $this->error = '';

        $device = $this->findDevice($deviceId, onlyActive: false);

        if (! $device instanceof PrinterDevice) {
            $this->error = 'That print server is not paired with this account.';

            return;
        }

        $device->forceFill(['is_active' => ! $device->is_active])->save();

        $this->status = $device->is_active ? "{$device->name} is in use again." : "{$device->name} is switched off.";
    }

    /** Unpair a device, which also drops the roles that pointed at it. */
    public function forget(int $deviceId): void
    {
        $this->status = '';
        $this->error = '';

        $device = $this->findDevice($deviceId, onlyActive: false);

        if (! $device instanceof PrinterDevice) {
            $this->error = 'That print server is not paired with this account.';

            return;
        }

        $name = $device->name;
        $device->delete();

        $this->status = "{$name} is no longer paired. Scan its QR code to pair it again.";
        $this->loadAssignments();
    }

    /**
     * @return Collection<int, PrinterDevice>
     */
    public function devices(): Collection
    {
        try {
            return app(AvonezPosPrinterClient::class)->devices(onlyActive: false);
        } catch (OwnerNotResolvable $e) {
            $this->error = $e->getMessage();

            /** @var Collection<int, PrinterDevice> $empty */
            $empty = new Collection;

            return $empty;
        }
    }

    /**
     * @return array<string, string>
     */
    public function roles(): array
    {
        return app(AvonezPosPrinterClient::class)->roles();
    }

    public function render(): View
    {
        return view('avonez-laravel-pos-printer-client::livewire.printer-devices', [
            'devices' => $this->devices(),
            'roles' => $this->roles(),
            'printerTypes' => PrinterType::cases(),
            'scriptUrl' => route((string) config('avonez-laravel-pos-printer-client.routes.name_prefix', 'avonez-pos-printer.').'script'),
        ]);
    }

    protected function findDevice(int $deviceId, bool $onlyActive = false): ?PrinterDevice
    {
        try {
            $device = app(AvonezPosPrinterClient::class)->device($deviceId);
        } catch (OwnerNotResolvable $e) {
            $this->error = $e->getMessage();

            return null;
        }

        if ($onlyActive && $device !== null && ! $device->is_active) {
            return null;
        }

        return $device;
    }

    /** Fill the form from what is stored, so the selects open on current values. */
    protected function loadAssignments(): void
    {
        $this->assignments = [];

        try {
            $stored = app(AvonezPosPrinterClient::class)->assignments();
        } catch (OwnerNotResolvable) {
            return;
        }

        foreach (array_keys($this->roles()) as $role) {
            $assignment = $stored->firstWhere('role', $role);

            $this->assignments[$role] = [
                'device_id' => $assignment?->device_id,
                'printer_id' => $assignment?->printer_id,
                'type' => $assignment?->type?->value,
                'copies' => $assignment instanceof PrinterAssignment ? $assignment->copies : 1,
            ];
        }
    }
}
