<?php

declare(strict_types=1);

use AvonezPosPrinterClient\AvonezPosPrinterClient\AvonezPosPrinterClient;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Data\PrinterInfo;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Enums\PrinterConnection as ConnectionKind;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Enums\PrinterType;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Exceptions\InvalidSetupCode;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Models\PrinterDevice;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Tests\Fixtures\Branch;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

const PAYLOAD = 'posprint://setup?url=http%3A%2F%2F192.168.1.92%3A9123&token=66JmhOEuITPlOzBtiaFoRlyjAeeXlSBjOHFyIyo6';

/** @return list<array<string, mixed>> */
function reportedPrinters(): array
{
    return [
        ['id' => 1, 'name' => 'Receipt', 'type' => 'thermal_bill_printer', 'connection' => 'usb', 'paper_width_mm' => 80, 'is_default' => true],
        ['id' => 2, 'name' => 'Office', 'type' => 'inkjet_or_laser_printer', 'connection' => 'network', 'paper_width_mm' => 210, 'is_default' => false],
    ];
}

it('stores a scanned pairing code as a device owned by the current owner', function () {
    $branch = $this->branch();

    $device = app(AvonezPosPrinterClient::class)->register(PAYLOAD, printers: reportedPrinters());

    expect($device->base_url)->toBe('http://192.168.1.92:9123')
        ->and($device->token)->toBe('66JmhOEuITPlOzBtiaFoRlyjAeeXlSBjOHFyIyo6')
        ->and($device->owner_type)->toBe($branch->getMorphClass())
        ->and($device->owner_id)->toBe((string) $branch->getKey())
        ->and($device->is_active)->toBeTrue()
        ->and($device->last_seen_at)->not->toBeNull()
        ->and($device->printers)->toHaveCount(2);
});

it('names a device after its host when no name is given', function () {
    $this->branch();

    expect(app(AvonezPosPrinterClient::class)->register(PAYLOAD)->name)->toBe('192.168.1.92:9123');
});

it('keeps a name the operator typed', function () {
    $this->branch();

    expect(app(AvonezPosPrinterClient::class)->register(PAYLOAD, name: 'Front counter')->name)->toBe('Front counter');
});

it('encrypts the token at rest', function () {
    $this->branch();

    $device = app(AvonezPosPrinterClient::class)->register(PAYLOAD);

    $stored = (string) DB::table($device->getTable())->where('id', $device->id)->value('token');

    expect($stored)->not->toBe($device->token)
        ->and($stored)->not->toContain('66JmhOEu')
        ->and($device->fresh()?->token)->toBe('66JmhOEuITPlOzBtiaFoRlyjAeeXlSBjOHFyIyo6');
});

it('updates the token instead of pairing a second record for the same server', function () {
    $this->branch();
    $printers = app(AvonezPosPrinterClient::class);

    $first = $printers->register(PAYLOAD);
    $second = $printers->register('posprint://setup?url=http%3A%2F%2F192.168.1.92%3A9123&token=rotated-token');

    expect($second->id)->toBe($first->id)
        ->and($second->token)->toBe('rotated-token')
        ->and(PrinterDevice::query()->count())->toBe(1);
});

it('lets two owners pair the same print server separately', function () {
    /** @var Branch $first */
    $first = Branch::query()->create(['name' => 'One']);
    /** @var Branch $second */
    $second = Branch::query()->create(['name' => 'Two']);

    $printers = app(AvonezPosPrinterClient::class);

    AvonezPosPrinterClient::resolveOwnerUsing(fn (): Branch => $first);
    $printers->register(PAYLOAD);

    AvonezPosPrinterClient::resolveOwnerUsing(fn (): Branch => $second);
    $printers->register(PAYLOAD);

    expect(PrinterDevice::query()->count())->toBe(2)
        ->and($printers->devices())->toHaveCount(1);
});

it('never shows one owner the devices of another', function () {
    /** @var Branch $mine */
    $mine = Branch::query()->create(['name' => 'Mine']);
    /** @var Branch $theirs */
    $theirs = Branch::query()->create(['name' => 'Theirs']);

    $printers = app(AvonezPosPrinterClient::class);

    AvonezPosPrinterClient::resolveOwnerUsing(fn (): Branch => $theirs);
    $hidden = $printers->register(PAYLOAD);

    AvonezPosPrinterClient::resolveOwnerUsing(fn (): Branch => $mine);

    expect($printers->devices())->toBeEmpty()
        ->and($printers->device($hidden->id))->toBeNull();
});

it('rejects a payload that is not a pairing code', function () {
    $this->branch();

    app(AvonezPosPrinterClient::class)->register('https://example.com');
})->throws(InvalidSetupCode::class);

it('caches the printers a device reports', function () {
    $this->branch();

    $device = app(AvonezPosPrinterClient::class)->register(PAYLOAD, printers: reportedPrinters());
    $receipt = $device->printers->firstWhere('remote_id', 1);

    expect($receipt?->name)->toBe('Receipt')
        ->and($receipt?->type)->toBe(PrinterType::THERMAL_BILL_PRINTER)
        ->and($receipt?->paper_width_mm)->toBe(80)
        ->and($receipt?->is_default)->toBeTrue()
        ->and($receipt?->isThermal())->toBeTrue()
        ->and($receipt?->reference())->toBe('1');
});

it('reads how a printer is attached without colliding with the eloquent connection', function () {
    $this->branch();

    $device = app(AvonezPosPrinterClient::class)->register(PAYLOAD, printers: reportedPrinters());

    /**
     * Guards a trap: Eloquent's own $connection property holds the database
     * connection name, so the column is connection_type and this must come back
     * as the enum rather than "testing".
     */
    expect($device->printers->firstWhere('remote_id', 1)?->connection_type)
        ->toBe(ConnectionKind::USB)
        ->and($device->printers->firstWhere('remote_id', 2)?->connection_type)
        ->toBe(ConnectionKind::NETWORK)
        ->and($device->printers->firstWhere('remote_id', 1)?->toInfo()->connection)
        ->toBe(ConnectionKind::USB);
});

it('accepts printer data objects as well as arrays', function () {
    $this->branch();

    $device = app(AvonezPosPrinterClient::class)->register(PAYLOAD, printers: [
        new PrinterInfo(id: 5, name: 'Kitchen', type: PrinterType::THERMAL_BILL_PRINTER, paperWidthMm: 80),
    ]);

    expect($device->printers->first()?->name)->toBe('Kitchen');
});

it('deactivates a printer that disappeared rather than deleting it', function () {
    $this->branch();

    $device = app(AvonezPosPrinterClient::class)->register(PAYLOAD, printers: reportedPrinters());
    $device->syncPrinters([reportedPrinters()[0]]);

    expect($device->printers()->count())->toBe(2)
        ->and($device->printers()->where('is_active', true)->count())->toBe(1)
        ->and($device->printers()->where('remote_id', 2)->first()?->is_active)->toBeFalse();
});

it('brings a printer back when the device reports it again', function () {
    $this->branch();

    $device = app(AvonezPosPrinterClient::class)->register(PAYLOAD, printers: reportedPrinters());
    $device->syncPrinters([]);
    $device->syncPrinters(reportedPrinters());

    expect($device->printers()->where('is_active', true)->count())->toBe(2);
});

it('ignores a reported printer with no id or no name', function () {
    $this->branch();

    $device = app(AvonezPosPrinterClient::class)->register(PAYLOAD, printers: [
        ['id' => 0, 'name' => 'Nameless id'],
        ['id' => 3, 'name' => ''],
        ['id' => 4, 'name' => 'Real'],
    ]);

    expect($device->printers()->where('is_active', true)->pluck('name')->all())->toBe(['Real']);
});

it('records when a device was last synced and seen', function () {
    $this->branch();

    $device = app(AvonezPosPrinterClient::class)->register(PAYLOAD, printers: reportedPrinters());

    expect($device->last_synced_at)->not->toBeNull()
        ->and($device->seenWithin(300))->toBeTrue();
});

it('syncs a device from the server when the application shares its network', function () {
    $this->branch();

    Http::fake(['*/api/printers' => Http::response(reportedPrinters())]);

    $device = app(AvonezPosPrinterClient::class)->register(PAYLOAD);

    expect(app(AvonezPosPrinterClient::class)->sync($device)->printers)->toHaveCount(2);
});

it('builds a connection bound to the device address and token', function () {
    $this->branch();

    Http::fake(['*' => Http::response(['status' => 'ok'])]);

    $device = app(AvonezPosPrinterClient::class)->register(PAYLOAD);

    expect(app(AvonezPosPrinterClient::class)->for($device)->health()->ok)->toBeTrue();

    Http::assertSent(fn ($request): bool => $request->url() === 'http://192.168.1.92:9123/api/health');
});

it('reissues the pairing code for a stored device', function () {
    $this->branch();

    $device = app(AvonezPosPrinterClient::class)->register(PAYLOAD);

    expect($device->setupCode()->toUri())->toBe(PAYLOAD)
        ->and($device->host)->toBe('192.168.1.92:9123');
});

it('normalises a base url written with a trailing slash', function () {
    $branch = $this->branch();

    $device = new PrinterDevice;
    $device->owner_type = $branch->getMorphClass();
    $device->owner_id = (string) $branch->getKey();
    $device->name = 'Counter';
    $device->base_url = 'http://10.0.0.5:9123/';
    $device->token = 'abc';
    $device->save();

    expect($device->base_url)->toBe('http://10.0.0.5:9123');
});

it('drops a device printers and roles when it is unpaired', function () {
    $this->branch();
    $printers = app(AvonezPosPrinterClient::class);

    $device = $printers->register(PAYLOAD, printers: reportedPrinters());
    $printers->assign('kot', $device, $device->printers->first());

    $device->delete();

    expect(DB::table((string) config('avonez-laravel-pos-printer-client.tables.printers'))->count())->toBe(0)
        ->and(DB::table((string) config('avonez-laravel-pos-printer-client.tables.assignments'))->count())->toBe(0);
});

it('caches the media each printer type reports, not just a roll width', function () {
    $this->branch();

    $device = app(AvonezPosPrinterClient::class)->register(PAYLOAD, printers: [
        ['id' => 1, 'name' => 'Counter', 'type' => 'pos', 'connection' => 'network', 'paper_width_mm' => 80, 'is_default' => true],
        ['id' => 2, 'name' => 'Labels', 'type' => 'label', 'connection' => 'usb', 'label_width_mm' => 70, 'label_height_mm' => 30],
        ['id' => 3, 'name' => 'Office', 'type' => 'laser', 'connection' => 'usb', 'page_size' => 'a4'],
    ]);

    $printers = $device->printers()->orderBy('remote_id')->get();

    expect($printers[0]->paper_width_mm)->toBe(80)
        ->and($printers[0]->media()?->toArray())->toBe(['paper_width_mm' => 80])
        ->and($printers[1]->label_width_mm)->toBe(70.0)
        ->and($printers[1]->label_height_mm)->toBe(30.0)
        ->and($printers[1]->isLabel())->toBeTrue()
        ->and($printers[1]->media()?->toArray())->toBe(['label_width_mm' => 70.0, 'label_height_mm' => 30.0])
        ->and($printers[2]->page_size)->toBe('a4')
        ->and($printers[2]->isDocument())->toBeTrue()
        ->and($printers[2]->toBrowserPayload())->toHaveKey('page_size', 'a4');
});

it('finds printers by type whichever spelling they were synced under', function () {
    $this->branch();

    $device = app(AvonezPosPrinterClient::class)->register(PAYLOAD, printers: [
        ['id' => 1, 'name' => 'Counter', 'type' => 'pos'],
        ['id' => 2, 'name' => 'Old till', 'type' => 'thermal_bill_printer'],
        ['id' => 3, 'name' => 'Labels', 'type' => 'label'],
        ['id' => 4, 'name' => 'Office', 'type' => 'inkjet_or_laser_printer'],
    ]);

    expect($device->printers()->receipt()->pluck('name')->all())->toBe(['Counter', 'Old till'])
        ->and($device->printers()->label()->pluck('name')->all())->toBe(['Labels'])
        ->and($device->printers()->document()->pluck('name')->all())->toBe(['Office'])
        ->and($device->printers()->thermal()->pluck('name')->all())->toBe(['Counter', 'Old till', 'Labels']);
});
