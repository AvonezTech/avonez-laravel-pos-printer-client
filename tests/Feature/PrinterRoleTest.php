<?php

declare(strict_types=1);

use AvonezPosPrinterClient\AvonezPosPrinterClient\AvonezPosPrinterClient;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Enums\PrinterType;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Exceptions\PosPrinterException;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Models\PrinterDevice;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Tests\Fixtures\Branch;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

function pairedDevice(string $url = 'http://192.168.1.92:9123'): PrinterDevice
{
    return app(AvonezPosPrinterClient::class)->register(
        'posprint://setup?url='.rawurlencode($url).'&token=tok',
        printers: [
            ['id' => 1, 'name' => 'Receipt', 'type' => 'thermal_bill_printer', 'paper_width_mm' => 80, 'is_default' => true],
            ['id' => 2, 'name' => 'Office', 'type' => 'inkjet_or_laser_printer', 'paper_width_mm' => 210],
        ],
    );
}

it('points a role at a printer on a device', function () {
    $this->branch();
    $device = pairedDevice();
    $receipt = $device->printers->firstWhere('remote_id', 1);

    $assignment = app(AvonezPosPrinterClient::class)->assign('kot', $device, $receipt, copies: 2);

    expect($assignment->role)->toBe('kot')
        ->and($assignment->device_id)->toBe($device->id)
        ->and($assignment->printer_id)->toBe($receipt?->id)
        ->and($assignment->copies)->toBe(2)
        ->and($assignment->type)->toBe(PrinterType::THERMAL_BILL_PRINTER)
        ->and($assignment->label())->toBe('Kitchen order ticket')
        ->and($assignment->printerReference())->toBe('1');
});

it('keeps one printer per role per owner', function () {
    $this->branch();
    $device = pairedDevice();
    $printers = app(AvonezPosPrinterClient::class);

    $printers->assign('kot', $device, $device->printers->firstWhere('remote_id', 1));
    $printers->assign('kot', $device, $device->printers->firstWhere('remote_id', 2));

    expect($printers->assignments())->toHaveCount(1)
        ->and($printers->assignment('kot')?->printer?->name)->toBe('Office');
});

it('leaves the choice to the print server when no printer is named', function () {
    $this->branch();
    $device = pairedDevice();

    $assignment = app(AvonezPosPrinterClient::class)->assign('receipt', $device);

    expect($assignment->printer_id)->toBeNull()
        ->and($assignment->printerReference())->toBeNull()
        ->and($assignment->printArguments())->toBe(['printer' => null, 'type' => null, 'copies' => 1]);
});

it('lets a role name a printer type and leave the choice to the print server', function () {
    $this->branch();
    $device = pairedDevice();

    $assignment = app(AvonezPosPrinterClient::class)
        ->assign('receipt', $device, type: PrinterType::THERMAL_BILL_PRINTER);

    expect($assignment->printer_id)->toBeNull()
        ->and($assignment->type)->toBe(PrinterType::THERMAL_BILL_PRINTER)
        ->and($assignment->printArguments())
        ->toBe(['printer' => null, 'type' => 'thermal_bill_printer', 'copies' => 1]);
});

it('accepts a printer type written as a string', function () {
    $this->branch();

    expect(app(AvonezPosPrinterClient::class)->assign('receipt', pairedDevice(), type: 'inkjet_or_laser_printer')->type)
        ->toBe(PrinterType::INKJET_OR_LASER_PRINTER);
});

it('refuses a printer type the print server does not know', function () {
    $this->branch();

    app(AvonezPosPrinterClient::class)->assign('receipt', pairedDevice(), type: 'laser_cutter');
})->throws(PosPrinterException::class, 'not a printer type the print server knows');

it('prefers a named printer own type over a requested one', function () {
    $this->branch();
    $device = pairedDevice();

    $assignment = app(AvonezPosPrinterClient::class)->assign(
        'document',
        $device,
        $device->printers->firstWhere('remote_id', 2),
        type: PrinterType::THERMAL_BILL_PRINTER,
    );

    expect($assignment->type)->toBe(PrinterType::INKJET_OR_LASER_PRINTER);
});

it('sends the role printer type when no printer is named', function () {
    $this->branch();
    Http::fake(['*/api/templates/pos/estimate/print' => Http::response(['id' => 1, 'status' => 'printed'])]);

    app(AvonezPosPrinterClient::class)->assign('receipt', pairedDevice(), type: PrinterType::THERMAL_BILL_PRINTER);
    app(AvonezPosPrinterClient::class)->printTemplateFor('receipt', 'pos/estimate');

    Http::assertSent(fn (Request $request): bool => $request['type'] === 'thermal_bill_printer'
        && ! isset($request['printer']));
});

it('refuses a printer that is not on the chosen device', function () {
    $this->branch();
    $first = pairedDevice();
    $second = pairedDevice('http://192.168.1.93:9123');

    app(AvonezPosPrinterClient::class)->assign('kot', $second, $first->printers->first());
})->throws(PosPrinterException::class, 'not on the selected print server');

it('refuses to attach another owner device to a role', function () {
    /** @var Branch $theirs */
    $theirs = Branch::query()->create(['name' => 'Theirs']);
    AvonezPosPrinterClient::resolveOwnerUsing(fn (): Branch => $theirs);
    $theirDevice = pairedDevice();

    /** @var Branch $mine */
    $mine = Branch::query()->create(['name' => 'Mine']);
    AvonezPosPrinterClient::resolveOwnerUsing(fn (): Branch => $mine);

    app(AvonezPosPrinterClient::class)->assign('kot', $theirDevice);
})->throws(PosPrinterException::class, 'belongs to a different owner');

it('clamps copies to what the print server accepts', function () {
    $this->branch();
    $device = pairedDevice();
    $printers = app(AvonezPosPrinterClient::class);

    expect($printers->assign('kot', $device, null, copies: 0)->copies)->toBe(1)
        ->and($printers->assign('bot', $device, null, copies: 500)->copies)->toBe(99);
});

it('clears a role', function () {
    $this->branch();
    $device = pairedDevice();
    $printers = app(AvonezPosPrinterClient::class);

    $printers->assign('kot', $device);

    expect($printers->unassign('kot'))->toBeTrue()
        ->and($printers->assignment('kot'))->toBeNull()
        ->and($printers->unassign('kot'))->toBeFalse();
});

it('keeps roles separate between owners', function () {
    /** @var Branch $first */
    $first = Branch::query()->create(['name' => 'One']);
    /** @var Branch $second */
    $second = Branch::query()->create(['name' => 'Two']);
    $printers = app(AvonezPosPrinterClient::class);

    AvonezPosPrinterClient::resolveOwnerUsing(fn (): Branch => $first);
    $printers->assign('kot', pairedDevice());

    AvonezPosPrinterClient::resolveOwnerUsing(fn (): Branch => $second);

    expect($printers->assignment('kot'))->toBeNull();
});

it('prints a template on whichever printer holds the role', function () {
    $this->branch();
    config()->set('avonez-laravel-pos-printer-client.templates.validate', false);
    Http::fake(['*/api/templates/pos/kot/print' => Http::response(['id' => 1, 'status' => 'printed'])]);

    $device = pairedDevice();
    app(AvonezPosPrinterClient::class)->assign('kot', $device, $device->printers->firstWhere('remote_id', 1), copies: 2);

    $job = app(AvonezPosPrinterClient::class)->printTemplateFor('kot', 'pos/kot', ['heading' => 'KITCHEN']);

    expect($job->printed())->toBeTrue();

    Http::assertSent(fn (Request $request): bool => $request->url() === 'http://192.168.1.92:9123/api/templates/pos/kot/print'
        && $request['printer'] === '1'
        && $request['copies'] === 2
        && $request['attributes'] === ['heading' => 'KITCHEN']);
});

it('says which role has no printer rather than printing nowhere', function () {
    $this->branch();

    app(AvonezPosPrinterClient::class)->printTemplateFor('kot', 'pos/kot');
})->throws(PosPrinterException::class, 'No printer is assigned to the "kot" role');

it('opens a connection for a role', function () {
    $this->branch();
    Http::fake(['*' => Http::response(['status' => 'ok'])]);

    app(AvonezPosPrinterClient::class)->assign('kot', pairedDevice());

    expect(app(AvonezPosPrinterClient::class)->forRole('kot')?->health()->ok)->toBeTrue()
        ->and(app(AvonezPosPrinterClient::class)->forRole('label'))->toBeNull();
});

it('lists the roles an application defines', function () {
    expect(app(AvonezPosPrinterClient::class)->roles())
        ->toHaveKeys(['receipt', 'kot', 'bot', 'label', 'document']);
});
