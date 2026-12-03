<?php

declare(strict_types=1);

use AvonezPosPrinterClient\AvonezPosPrinterClient\AvonezPosPrinterClient;
use AvonezPosPrinterClient\AvonezPosPrinterClient\AvonezPosPrinterClientServiceProvider;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Livewire\PrinterDevices;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Livewire\ScanPrinter;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Models\PrinterDevice;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Tests\Fixtures\Branch;
use Livewire\Exceptions\ComponentNotFoundException;
use Livewire\Livewire;

const SCAN = 'posprint://setup?url=http%3A%2F%2F192.168.1.92%3A9123&token=scanned-token';

/** @return list<array<string, mixed>> */
function scannedPrinters(): array
{
    return [
        ['id' => 1, 'name' => 'Receipt', 'type' => 'thermal_bill_printer', 'connection' => 'usb', 'paper_width_mm' => 80, 'is_default' => true],
        ['id' => 2, 'name' => 'Office', 'type' => 'inkjet_or_laser_printer', 'connection' => 'network', 'paper_width_mm' => 210, 'is_default' => false],
    ];
}

/**
 * Whether an alias resolves to a component. Livewire::exists() would say the
 * same, but it only arrived in Livewire 4, and resolving the alias is the one
 * check that reads the registry on every version the package supports.
 */
function livewireRegistered(string $alias): bool
{
    try {
        Livewire::new($alias);

        return true;
    } catch (ComponentNotFoundException) {
        return false;
    }
}

it('registers both components under their configured aliases', function () {
    expect(livewireRegistered('avonez-pos-printer.scan-printer'))->toBeTrue()
        ->and(livewireRegistered('avonez-pos-printer.printer-devices'))->toBeTrue();
});

it('renders the pairing screen', function () {
    $this->branch();

    Livewire::test(ScanPrinter::class)
        ->assertOk()
        ->assertSee('Connect a printer')
        ->assertSeeHtml('avonezPrinterScanner');
});

/**
 * The browser does the scanning, the reachability check and the printer read,
 * because only it is on the print server's network. The component stores the
 * result, which is what these tests drive.
 */
it('stores a device and its printers from what the browser scanned', function () {
    $branch = $this->branch();

    Livewire::test(ScanPrinter::class)
        ->set('name', 'Front counter')
        ->call('pair', SCAN, scannedPrinters())
        ->assertSet('error', '')
        ->assertSet('status', 'Paired Front counter with 2 printers.')
        ->assertDispatched('avonez-printer-paired');

    $device = PrinterDevice::query()->sole();

    expect($device->name)->toBe('Front counter')
        ->and($device->base_url)->toBe('http://192.168.1.92:9123')
        ->and($device->token)->toBe('scanned-token')
        ->and($device->owner_id)->toBe((string) $branch->getKey())
        ->and($device->printers)->toHaveCount(2);
});

it('counts a single printer in the singular', function () {
    $this->branch();

    Livewire::test(ScanPrinter::class)
        ->call('pair', SCAN, [scannedPrinters()[0]])
        ->assertSet('status', 'Paired 192.168.1.92:9123 with 1 printer.');
});

it('reports a scan that is not a pairing code without storing anything', function () {
    $this->branch();

    Livewire::test(ScanPrinter::class)
        ->call('pair', 'https://example.com')
        ->assertSet('status', '')
        ->assertSet('error', fn (string $error): bool => str_contains($error, 'posprint://setup'));

    expect(PrinterDevice::query()->count())->toBe(0);
});

it('refuses a printer list it cannot read rather than storing nonsense', function () {
    $this->branch();

    Livewire::test(ScanPrinter::class)
        ->call('pair', SCAN, [['id' => 'abc', 'name' => '']])
        ->assertSet('error', fn (string $error): bool => str_contains($error, 'could not read'));

    expect(PrinterDevice::query()->count())->toBe(0);
});

it('explains itself when the application has not named an owner', function () {
    Livewire::test(ScanPrinter::class)
        ->call('pair', SCAN)
        ->assertSet('error', fn (string $error): bool => str_contains($error, 'owner resolver'));

    expect(PrinterDevice::query()->count())->toBe(0);
});

it('lists the paired devices and their printers', function () {
    $this->branch();
    app(AvonezPosPrinterClient::class)->register(SCAN, name: 'Front counter', printers: scannedPrinters());

    Livewire::test(PrinterDevices::class)
        ->assertOk()
        ->assertSee('Front counter')
        ->assertSee('192.168.1.92:9123')
        ->assertSee('Receipt')
        ->assertSee('Office')
        ->assertSee('Kitchen order ticket');
});

it('says so when nothing is paired yet', function () {
    $this->branch();

    Livewire::test(PrinterDevices::class)->assertSee('No printer is connected yet');
});

it('assigns a role to a printer', function () {
    $this->branch();
    $device = app(AvonezPosPrinterClient::class)->register(SCAN, printers: scannedPrinters());
    $receipt = $device->printers->firstWhere('remote_id', 1);

    Livewire::test(PrinterDevices::class)
        ->set('assignments.kot.device_id', $device->id)
        ->set('assignments.kot.printer_id', $receipt?->id)
        ->set('assignments.kot.copies', 2)
        ->call('assign', 'kot')
        ->assertSet('error', '')
        ->assertSet('status', 'Kitchen order ticket now prints on Receipt.');

    $assignment = app(AvonezPosPrinterClient::class)->assignment('kot');

    expect($assignment?->printer_id)->toBe($receipt?->id)
        ->and($assignment?->copies)->toBe(2);
});

it('assigns a role to a printer type, letting the print server choose', function () {
    $this->branch();
    $device = app(AvonezPosPrinterClient::class)->register(SCAN, printers: scannedPrinters());

    Livewire::test(PrinterDevices::class)
        ->set('assignments.receipt.device_id', $device->id)
        ->set('assignments.receipt.printer_id', null)
        ->set('assignments.receipt.type', 'thermal_bill_printer')
        ->call('assign', 'receipt')
        ->assertSet('error', '')
        ->assertSet('status', fn (string $status): bool => str_contains($status, 'chosen by the print server'));

    expect(app(AvonezPosPrinterClient::class)->assignment('receipt')?->type?->value)
        ->toBe('thermal_bill_printer');
});

it('refuses a printer type that is not one the print server knows', function () {
    $this->branch();
    $device = app(AvonezPosPrinterClient::class)->register(SCAN, printers: scannedPrinters());

    Livewire::test(PrinterDevices::class)
        ->set('assignments.receipt.device_id', $device->id)
        ->set('assignments.receipt.type', 'laser_cutter')
        ->call('assign', 'receipt')
        ->assertSet('error', 'Choose a print server before saving this role.');

    expect(app(AvonezPosPrinterClient::class)->assignment('receipt'))->toBeNull();
});

it('opens the form on the roles already stored', function () {
    $this->branch();
    $device = app(AvonezPosPrinterClient::class)->register(SCAN, printers: scannedPrinters());
    $receipt = $device->printers->firstWhere('remote_id', 1);
    app(AvonezPosPrinterClient::class)->assign('label', $device, $receipt, copies: 3);

    Livewire::test(PrinterDevices::class)
        ->assertSet('assignments.label.device_id', $device->id)
        ->assertSet('assignments.label.printer_id', $receipt?->id)
        ->assertSet('assignments.label.copies', 3)
        ->assertSet('assignments.kot.device_id', null);
});

it('refuses a role name the application does not define', function () {
    $this->branch();
    $device = app(AvonezPosPrinterClient::class)->register(SCAN, printers: scannedPrinters());

    Livewire::test(PrinterDevices::class)
        ->set('assignments.hacked.device_id', $device->id)
        ->call('assign', 'hacked')
        ->assertSet('error', 'That is not a printer role this application defines.');

    expect(app(AvonezPosPrinterClient::class)->assignments())->toBeEmpty();
});

it('asks for a print server before saving a role', function () {
    $this->branch();

    Livewire::test(PrinterDevices::class)
        ->call('assign', 'kot')
        ->assertSet('error', 'Choose a print server before saving this role.');
});

it('refuses a device belonging to another owner', function () {
    /** @var Branch $theirs */
    $theirs = Branch::query()->create(['name' => 'Theirs']);
    AvonezPosPrinterClient::resolveOwnerUsing(fn (): Branch => $theirs);
    $hidden = app(AvonezPosPrinterClient::class)->register(SCAN, printers: scannedPrinters());

    /** @var Branch $mine */
    $mine = Branch::query()->create(['name' => 'Mine']);
    AvonezPosPrinterClient::resolveOwnerUsing(fn (): Branch => $mine);

    Livewire::test(PrinterDevices::class)
        ->set('assignments.kot.device_id', $hidden->id)
        ->call('assign', 'kot')
        ->assertSet('error', 'That print server is not paired with this account.');
});

it('clears a role', function () {
    $this->branch();
    $device = app(AvonezPosPrinterClient::class)->register(SCAN, printers: scannedPrinters());
    app(AvonezPosPrinterClient::class)->assign('kot', $device);

    Livewire::test(PrinterDevices::class)
        ->call('unassign', 'kot')
        ->assertSet('status', 'Role cleared.');

    expect(app(AvonezPosPrinterClient::class)->assignment('kot'))->toBeNull();
});

it('stores the printer list a browser read from a device', function () {
    $this->branch();
    $device = app(AvonezPosPrinterClient::class)->register(SCAN, printers: scannedPrinters());

    Livewire::test(PrinterDevices::class)
        ->call('syncPrinters', $device->id, [['id' => 7, 'name' => 'Kitchen', 'type' => 'thermal_bill_printer']])
        ->assertSet('status', fn (string $status): bool => str_contains($status, 'reported 1 printer'));

    expect($device->fresh()?->printers()->where('is_active', true)->pluck('name')->all())->toBe(['Kitchen']);
});

it('switches a device off and on again', function () {
    $this->branch();
    $device = app(AvonezPosPrinterClient::class)->register(SCAN, name: 'Counter', printers: scannedPrinters());

    Livewire::test(PrinterDevices::class)
        ->call('toggleActive', $device->id)
        ->assertSet('status', 'Counter is switched off.')
        ->call('toggleActive', $device->id)
        ->assertSet('status', 'Counter is in use again.');

    expect($device->fresh()?->is_active)->toBeTrue();
});

it('renames a device', function () {
    $this->branch();
    $device = app(AvonezPosPrinterClient::class)->register(SCAN, printers: scannedPrinters());

    Livewire::test(PrinterDevices::class)
        ->call('rename', $device->id, '  Bar counter  ')
        ->assertSet('status', 'Renamed.');

    expect($device->fresh()?->name)->toBe('Bar counter');
});

it('refuses an empty device name', function () {
    $this->branch();
    $device = app(AvonezPosPrinterClient::class)->register(SCAN, name: 'Counter', printers: scannedPrinters());

    Livewire::test(PrinterDevices::class)
        ->call('rename', $device->id, '   ')
        ->assertSet('error', fn (string $error): bool => str_contains($error, 'up to 255 characters'));

    expect($device->fresh()?->name)->toBe('Counter');
});

it('unpairs a device and clears what pointed at it', function () {
    $this->branch();
    $device = app(AvonezPosPrinterClient::class)->register(SCAN, name: 'Counter', printers: scannedPrinters());
    app(AvonezPosPrinterClient::class)->assign('kot', $device);

    Livewire::test(PrinterDevices::class)
        ->call('forget', $device->id)
        ->assertSet('status', fn (string $status): bool => str_contains($status, 'no longer paired'));

    expect(PrinterDevice::query()->count())->toBe(0)
        ->and(app(AvonezPosPrinterClient::class)->assignments())->toBeEmpty();
});

it('refreshes its list when a pairing happens elsewhere on the page', function () {
    $this->branch();

    $component = Livewire::test(PrinterDevices::class)->assertSee('No printer is connected yet');

    app(AvonezPosPrinterClient::class)->register(SCAN, name: 'Front counter', printers: scannedPrinters());

    $component->dispatch('avonez-printer-paired', deviceId: 1)->assertSee('Front counter');
});

it('registers a component under an alias the application chooses', function () {
    config()->set('avonez-laravel-pos-printer-client.livewire.components.scan-printer', 'pos.connect-printer');

    (new AvonezPosPrinterClientServiceProvider($this->app))->boot();

    expect(livewireRegistered('pos.connect-printer'))->toBeTrue();
});

it('registers nothing when the application turns the components off', function () {
    config()->set('avonez-laravel-pos-printer-client.livewire.enabled', false);
    config()->set('avonez-laravel-pos-printer-client.livewire.components.scan-printer', 'pos.disabled-scanner');

    (new AvonezPosPrinterClientServiceProvider($this->app))->boot();

    expect(livewireRegistered('pos.disabled-scanner'))->toBeFalse();
});
