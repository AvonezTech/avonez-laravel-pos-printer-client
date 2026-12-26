<?php

declare(strict_types=1);

use AvonezPosPrinterClient\AvonezPosPrinterClient\Data\Media;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Data\PrinterInfo;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Data\PrintJob;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Data\TemplateDefinition;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Enums\JobStatus;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Enums\PrinterConnection as ConnectionKind;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Enums\PrinterType;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Exceptions\PosPrinterException;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Exceptions\PrinterRequestFailed;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Exceptions\PrinterUnreachable;
use AvonezPosPrinterClient\AvonezPosPrinterClient\PrinterConnection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;

/**
 * The payloads below mirror what the print server documents and returns, so a
 * change in its contract shows up as a failure here.
 */
function connection(): PrinterConnection
{
    return new PrinterConnection(
        baseUrl: 'http://192.168.1.92:9123',
        token: 'pairing-token',
        apiPrefix: '/api',
    );
}

it('reports a healthy server', function () {
    Http::fake(['http://192.168.1.92:9123/api/health' => Http::response(['status' => 'ok'])]);

    $health = connection()->health();

    expect($health->ok)->toBeTrue()
        ->and($health->status)->toBe('ok');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'http://192.168.1.92:9123/api/health');
});

it('treats an unreachable server as an answer rather than a fault', function () {
    Http::fake(fn () => throw new ConnectionException('no route to host'));

    $health = connection()->health();

    expect($health->ok)->toBeFalse()
        ->and($health->status)->toBe('unreachable');
});

it('reports an unhealthy server that answers with an error', function () {
    Http::fake(['*/api/health' => Http::response(['status' => 'degraded'], 503)]);

    expect(connection()->health()->ok)->toBeFalse();
});

it('sends the bearer token on authenticated calls but not on health', function () {
    Http::fake([
        '*/api/health' => Http::response(['status' => 'ok']),
        '*/api/printers' => Http::response([]),
    ]);

    connection()->health();
    connection()->printers();

    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/health')
        && ! $request->hasHeader('Authorization'));

    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/printers')
        && $request->header('Authorization') === ['Bearer pairing-token']);
});

it('reads the printer list', function () {
    Http::fake(['*/api/printers' => Http::response([
        ['id' => 1, 'name' => 'Receipt', 'type' => 'thermal_bill_printer', 'connection' => 'usb', 'paper_width_mm' => 80, 'is_default' => true],
        ['id' => 2, 'name' => 'Office', 'type' => 'inkjet_or_laser_printer', 'connection' => 'network', 'paper_width_mm' => 210, 'is_default' => false],
    ])]);

    $printers = connection()->printers();

    expect($printers)->toHaveCount(2)
        ->and($printers[0]->name)->toBe('Receipt')
        ->and($printers[0]->type)->toBe(PrinterType::THERMAL_BILL_PRINTER)
        ->and($printers[0]->connection)->toBe(ConnectionKind::USB)
        ->and($printers[0]->paperWidthMm)->toBe(80)
        ->and($printers[0]->isDefault)->toBeTrue()
        ->and($printers[0]->isThermal())->toBeTrue()
        ->and($printers[1]->isThermal())->toBeFalse();
});

it('raises a clear failure when the token is refused', function () {
    Http::fake(['*/api/printers' => Http::response(['message' => 'Invalid or missing API token.'], 401)]);

    connection()->printers();
})->throws(PrinterRequestFailed::class, 'rejected the API token');

it('explains an unreachable server in terms of the network split', function () {
    Http::fake(fn () => throw new ConnectionException('timed out'));

    connection()->printers();
})->throws(PrinterUnreachable::class, 'only answers on its own local network');

it('reads a recorded job', function () {
    Http::fake(['*/api/jobs/7' => Http::response([
        'id' => 7, 'printer_id' => 1, 'printer_name' => 'Receipt', 'file_name' => 'receipt.png',
        'mime_type' => 'image/png', 'copies' => 2, 'status' => 'printed', 'error' => null, 'source' => 'api',
        'created_at' => '2026-01-01T10:00:00.000000Z', 'updated_at' => '2026-01-01T10:00:00.000000Z',
    ])]);

    $job = connection()->job(7);

    expect($job)->toBeInstanceOf(PrintJob::class)
        ->and($job->id)->toBe(7)
        ->and($job->copies)->toBe(2)
        ->and($job->status)->toBe(JobStatus::PRINTED)
        ->and($job->printed())->toBeTrue()
        ->and($job->createdAt?->year)->toBe(2026);
});

it('prints an uploaded file as multipart form data', function () {
    Http::fake(['*/api/print' => Http::response([
        'id' => 1, 'printer_name' => 'Receipt', 'status' => 'printed', 'copies' => 3,
    ])]);

    $job = connection()->print(
        UploadedFile::fake()->create('receipt.pdf', 10, 'application/pdf'),
        printer: 'Receipt',
        type: PrinterType::THERMAL_BILL_PRINTER,
        copies: 3,
    );

    expect($job->printed())->toBeTrue()
        ->and($job->copies)->toBe(3);

    Http::assertSent(function (Request $request): bool {
        $fields = collect($request->data())->keyBy('name');

        return $request->url() === 'http://192.168.1.92:9123/api/print'
            && $request->isMultipart()
            && $fields->has('file')
            && $fields['printer']['contents'] === 'Receipt'
            && $fields['type']['contents'] === 'thermal_bill_printer'
            && $fields['copies']['contents'] === 3;
    });
});

it('surfaces the print server reason and the recorded job when a print fails', function () {
    Http::fake(['*/api/print' => Http::response([
        'id' => 9, 'status' => 'failed', 'error' => 'Printer is offline.', 'printer_name' => 'Receipt',
    ], 500)]);

    try {
        connection()->print(UploadedFile::fake()->create('a.pdf', 1, 'application/pdf'));
    } catch (PrinterRequestFailed $e) {
        expect($e->status)->toBe(500)
            ->and($e->job())->toHaveKey('error', 'Printer is offline.');

        return;
    }

    $this->fail('A failed print should raise PrinterRequestFailed.');
});

it('lists the templates the print server registers', function () {
    Http::fake(['*/api/templates' => Http::response(['templates' => [
        ['key' => 'pos/kot', 'label' => 'Kitchen Order Ticket (80mm)', 'stock' => 'continuous',
            'page' => ['width_mm' => 80, 'height_mm' => null, 'margin_mm' => 3],
            'attributes' => ['heading' => 'KITCHEN ORDER', 'items' => []]],
        ['key' => 'label/inventory-w-70-h-30-mm', 'label' => 'Inventory label 70 x 30 mm', 'stock' => 'sheet',
            'page' => ['width_mm' => 70, 'height_mm' => 30, 'margin_mm' => 1],
            'attributes' => ['sku' => 'E200L']],
    ]])]);

    $templates = connection()->templates();

    expect($templates)->toHaveCount(2)
        ->and($templates[0]->key)->toBe('pos/kot')
        ->and($templates[0]->group())->toBe('pos')
        ->and($templates[0]->page?->isRoll())->toBeTrue()
        ->and($templates[0]->isReceipt())->toBeTrue()
        ->and($templates[0]->accepts('heading'))->toBeTrue()
        ->and($templates[0]->accepts('nope'))->toBeFalse()
        ->and($templates[0]->ownAttributeNames())->toBe(['heading', 'items'])
        ->and($templates[1]->page?->isRoll())->toBeFalse()
        ->and($templates[1]->page?->heightMm)->toBe(30.0);
});

it('keeps the slash in a template key as two path segments', function () {
    Http::fake(['*/api/templates/pos/kot' => Http::response(['key' => 'pos/kot', 'label' => 'Kitchen Order Ticket (80mm)'])]);

    expect(connection()->template('pos/kot')->label)->toBe('Kitchen Order Ticket (80mm)');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'http://192.168.1.92:9123/api/templates/pos/kot');
});

it('returns raw pdf bytes for a template', function () {
    config()->set('avonez-laravel-pos-printer-client.templates.validate', false);
    Http::fake(['*/api/templates/a4/estimate/pdf' => Http::response('%PDF-1.7 fake', 200, ['Content-Type' => 'application/pdf'])]);

    $pdf = connection()->templatePdf('a4/estimate', ['document_number' => 'EST-1']);

    expect($pdf)->toStartWith('%PDF-1.7');

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && $request['attributes'] === ['document_number' => 'EST-1']);
});

it('renders a template as text', function () {
    config()->set('avonez-laravel-pos-printer-client.templates.validate', false);
    Http::fake(['*/api/templates/pos/kot/receipt' => Http::response([
        'template' => 'pos/kot', 'printer' => null, 'columns' => 48,
        'text' => "KITCHEN ORDER\nTable 4", 'lines' => ['KITCHEN ORDER', 'Table 4'],
    ])]);

    $receipt = connection()->templateReceipt('pos/kot', ['table' => '4'], columns: 48);

    expect($receipt->columns)->toBe(48)
        ->and($receipt->lines)->toBe(['KITCHEN ORDER', 'Table 4'])
        ->and($receipt->text)->toContain('KITCHEN ORDER');
});

it('prints a template with attributes, printer and copies', function () {
    config()->set('avonez-laravel-pos-printer-client.templates.validate', false);
    Http::fake(['*/api/templates/label/inventory-w-70-h-30-mm/print' => Http::response([
        'id' => 4, 'status' => 'printed', 'file_name' => 'label-inventory-w-70-h-30-mm.pdf', 'copies' => 2,
    ])]);

    $job = connection()->templatePrint(
        'label/inventory-w-70-h-30-mm',
        ['sku' => 'E200L-BLU', 'gap_mm' => 2],
        printer: '3',
        copies: 2,
    );

    expect($job->printed())->toBeTrue()
        ->and($job->id)->toBe(4);

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request['attributes'] === ['sku' => 'E200L-BLU', 'gap_mm' => 2]
        && $request['printer'] === '3'
        && $request['copies'] === 2);
});

it('passes on the print server reason for an undeclared template attribute', function () {
    config()->set('avonez-laravel-pos-printer-client.templates.validate', false);
    Http::fake(['*/api/templates/pos/kot/print' => Http::response([
        'message' => 'The Kitchen Order Ticket (80mm) template does not have an attribute named "unknown".',
    ], 422)]);

    connection()->templatePrint('pos/kot', ['unknown' => 'x']);
})->throws(PrinterRequestFailed::class, 'does not have an attribute named "unknown"');

it('verifies a server by checking health and then the token', function () {
    Http::fake([
        '*/api/health' => Http::response(['status' => 'ok']),
        '*/api/printers' => Http::response([['id' => 1, 'name' => 'Receipt']]),
    ]);

    expect(connection()->verify())->toBeTrue();
});

it('fails verification when the server is up but the token is stale', function () {
    Http::fake([
        '*/api/health' => Http::response(['status' => 'ok']),
        '*/api/printers' => Http::response(['message' => 'Invalid or missing API token.'], 401),
    ]);

    expect(connection()->verify())->toBeFalse();
});

it('honours a configured api prefix', function () {
    Http::fake(['*' => Http::response([])]);

    (new PrinterConnection(baseUrl: 'http://10.0.0.5:9123', token: 't', apiPrefix: '/printer-api'))->printers();

    Http::assertSent(fn (Request $request): bool => $request->url() === 'http://10.0.0.5:9123/printer-api/printers');
});

it('lists the server jobs newest first with filters', function () {
    Http::fake(['*/api/jobs*' => Http::response([
        'data' => [
            ['id' => 9, 'printer_id' => 1, 'status' => 'printed'],
            ['id' => 8, 'printer_id' => 1, 'status' => 'failed', 'error' => 'Out of paper'],
        ],
        'meta' => ['page' => 1, 'per_page' => 25, 'total' => 2],
    ])]);

    $jobs = connection()->jobs(['printer' => 1, 'status' => 'printed', 'since' => new DateTimeImmutable('2026-01-01T10:00:00+00:00')]);

    expect($jobs)->toHaveCount(2)
        ->and($jobs->first()->id)->toBe(9)
        ->and($jobs->last()->failed())->toBeTrue();

    Http::assertSent(fn ($request) => $request->method() === 'GET'
        && str_contains($request->url(), 'printer=1')
        && str_contains($request->url(), 'status=printed')
        && str_contains($request->url(), 'since=2026-01-01T10%3A00%3A00Z'));
});

it('asks the server for strict template validation when configured', function () {
    config()->set('avonez-laravel-pos-printer-client.templates.strict', true);
    config()->set('avonez-laravel-pos-printer-client.templates.validate', false);
    Http::fake(['*' => Http::response(['id' => 1, 'status' => 'printed'])]);

    connection()->templatePrint('pos/kot', ['table' => 'T-04']);

    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/api/templates/pos/kot/print?strict=1'));
});

it('reads the media a printer of each type reports', function () {
    Http::fake(['*/api/printers' => Http::response([
        ['id' => 1, 'name' => 'Counter', 'type' => 'pos', 'connection' => 'network', 'is_default' => true, 'paper_width_mm' => 80],
        ['id' => 2, 'name' => 'Labels', 'type' => 'label', 'connection' => 'usb', 'is_default' => true, 'label_width_mm' => 70, 'label_height_mm' => 30],
        ['id' => 3, 'name' => 'Office', 'type' => 'laser', 'connection' => 'usb', 'is_default' => true, 'page_size' => 'a4'],
    ])]);

    [$counter, $labels, $office] = connection()->printers();

    expect($counter->type)->toBe(PrinterType::POS)
        ->and($counter->isThermal())->toBeTrue()
        ->and($counter->media()?->toArray())->toBe(['paper_width_mm' => 80])
        ->and($labels->type)->toBe(PrinterType::LABEL)
        ->and($labels->isLabel())->toBeTrue()
        ->and($labels->media()?->toArray())->toBe(['label_width_mm' => 70.0, 'label_height_mm' => 30.0])
        ->and($office->type)->toBe(PrinterType::LASER)
        ->and($office->isDocument())->toBeTrue()
        ->and($office->isThermal())->toBeFalse()
        ->and($office->media()?->toArray())->toBe(['page_size' => 'a4']);
});

it('treats the older printer type spellings as the ones the server reports now', function () {
    Http::fake(['*/api/printers' => Http::response([
        ['id' => 1, 'name' => 'Receipt', 'type' => 'thermal_bill_printer'],
        ['id' => 2, 'name' => 'Office', 'type' => 'inkjet_or_laser_printer'],
    ])]);

    [$receipt, $office] = connection()->printers();

    expect($receipt->type?->canonical())->toBe(PrinterType::POS)
        ->and($receipt->isThermal())->toBeTrue()
        ->and($receipt->type?->isLegacy())->toBeTrue()
        ->and($office->type?->canonical())->toBe(PrinterType::LASER)
        ->and($office->isDocument())->toBeTrue();
});

it('lists the configured label sheet formats', function () {
    Http::fake(['*/api/label-formats' => Http::response(['formats' => [[
        'id' => 'oddy-24', 'name' => 'Oddy 24 labels (64 x 34 mm)', 'page_size' => 'a4',
        'label_width_mm' => 64, 'label_height_mm' => 34, 'columns' => 3, 'rows' => 8,
        'column_gap_mm' => 0, 'row_gap_mm' => 0, 'margin_left_mm' => 9, 'margin_top_mm' => 12.5,
    ]]])]);

    $formats = connection()->labelFormats();

    expect($formats)->toHaveCount(1)
        ->and($formats[0]->id)->toBe('oddy-24')
        ->and($formats[0]->perSheet())->toBe(24)
        ->and($formats[0]->sheetsFor(30))->toBe(2)
        ->and($formats[0]->sheetsFor(20, skip: 10))->toBe(2)
        ->and($formats[0]->marginTopMm)->toBe(12.5)
        ->and($formats[0]->toMedia(4)->toArray())->toBe(['label_format' => 'oddy-24', 'skip' => 4]);

    Http::assertSent(fn (Request $request): bool => $request->url() === 'http://192.168.1.92:9123/api/label-formats');
});

it('finds one label format by id and reports a missing one as null', function () {
    Http::fake(['*/api/label-formats' => Http::response(['formats' => [
        ['id' => 'oddy-24', 'name' => 'Oddy 24'],
    ]])]);

    expect(connection()->labelFormat('oddy-24')?->name)->toBe('Oddy 24')
        ->and(connection()->labelFormat('nope'))->toBeNull();
});

it('sends media overrides with a template print', function () {
    config()->set('avonez-laravel-pos-printer-client.templates.validate', false);
    Http::fake(['*/api/templates/pos/kot/print' => Http::response(['id' => 1, 'status' => 'printed'])]);

    connection()->templatePrint('pos/kot', ['table' => 'T-04'], media: Media::roll(58));

    Http::assertSent(fn (Request $request): bool => $request['media'] === ['paper_width_mm' => 58]);
});

it('carries a label run on down a part-used sheet', function () {
    config()->set('avonez-laravel-pos-printer-client.templates.validate', false);
    Http::fake(['*/api/templates/a4/labels/print' => Http::response(['id' => 2, 'status' => 'printed'])]);

    connection()->templatePrint(
        'a4/labels',
        ['items' => [['sku' => 'E200L', 'copies' => 3]]],
        type: PrinterType::LASER,
        media: Media::labelSheet('oddy-24', skip: 7),
    );

    Http::assertSent(fn (Request $request): bool => $request['type'] === 'laser'
        && $request['media'] === ['label_format' => 'oddy-24', 'skip' => 7]);
});

it('leaves media off a request that overrides nothing', function () {
    config()->set('avonez-laravel-pos-printer-client.templates.validate', false);
    Http::fake(['*' => Http::response(['id' => 1, 'status' => 'printed'])]);

    connection()->templatePrint('pos/kot', ['table' => 'T-04'], media: new Media);

    Http::assertSent(fn (Request $request): bool => ! array_key_exists('media', (array) $request->data()));
});

it('sends media with a pdf and a text receipt too', function () {
    config()->set('avonez-laravel-pos-printer-client.templates.validate', false);
    Http::fake([
        '*/api/templates/a4/invoice/pdf' => Http::response('%PDF-1.7', 200, ['Content-Type' => 'application/pdf']),
        '*/api/templates/pos/kot/receipt' => Http::response(['template' => 'pos/kot', 'columns' => 32, 'text' => '', 'lines' => []]),
    ]);

    connection()->templatePdf('a4/invoice', [], media: Media::sheet('letter'));
    connection()->templateReceipt('pos/kot', [], columns: 32, media: Media::roll(58));

    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/pdf')
        && $request['media'] === ['page_size' => 'letter']);

    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/receipt')
        && $request['columns'] === 32
        && $request['media'] === ['paper_width_mm' => 58]);
});

it('refuses a paper size the print server does not drive, before the request leaves', function () {
    Media::roll(65);
})->throws(PosPrinterException::class, '65mm is not a roll width');

it('refuses a sheet size the print server does not draw', function () {
    Media::sheet('tabloid');
})->throws(PosPrinterException::class, '"tabloid" is not a sheet size');

it('refuses a label gap and a skip outside the range the server accepts', function () {
    expect(fn () => Media::label(70, 30, gapMm: 80))->toThrow(PosPrinterException::class, 'between 0 and 50 mm')
        ->and(fn () => Media::labelSheet('oddy-24', skip: 1000))->toThrow(PosPrinterException::class, 'between 0 and 999');
});

it('reads the template media, document and printer type the server reports', function () {
    Http::fake(['*/api/templates' => Http::response(['templates' => [
        ['key' => 'pos/kot', 'label' => 'Kitchen Order Ticket (80mm)', 'stock' => 'continuous',
            'page' => ['width_mm' => 80, 'height_mm' => null, 'margin_mm' => 3],
            'attributes' => ['heading' => 'KITCHEN ORDER'], 'required' => [],
            'document' => 'kot', 'printer_type' => 'pos', 'media' => 'roll'],
        ['key' => 'label/product', 'label' => 'Product label (label printer)', 'stock' => 'sheet',
            'page' => ['width_mm' => 70, 'height_mm' => 30, 'margin_mm' => 1],
            'attributes' => ['currency' => '₹', 'items' => []], 'required' => ['items'],
            'item_keys' => ['product_name', 'sku', 'price'],
            'document' => 'label', 'printer_type' => 'label', 'media' => 'label'],
        ['key' => 'a4/labels', 'label' => 'Labels (A4 sheet)', 'stock' => 'sheet',
            'page' => ['width_mm' => 210, 'height_mm' => 297, 'margin_mm' => 0],
            'attributes' => ['items' => []], 'required' => ['items'],
            'document' => 'label', 'printer_type' => 'laser', 'media' => 'sheet'],
    ]])]);

    [$kot, $label, $sheet] = connection()->templates();

    expect($kot->mediaKind)->toBe('roll')
        ->and($kot->printerType)->toBe(PrinterType::POS)
        ->and($kot->isReceipt())->toBeTrue()
        ->and($kot->needsLabelFormat())->toBeFalse()
        ->and($label->document)->toBe('label')
        ->and($label->isLabel())->toBeTrue()
        ->and($label->itemKeys())->toBe(['product_name', 'sku', 'price'])
        ->and($label->needsLabelFormat())->toBeFalse()
        ->and($sheet->isDocument())->toBeTrue()
        ->and($sheet->needsLabelFormat())->toBeTrue();
});

it('knows which printer a template can reach', function () {
    $kot = TemplateDefinition::fromArray(['key' => 'pos/kot', 'label' => 'KOT', 'printer_type' => 'pos']);

    expect($kot->reaches(PrinterType::POS))->toBeTrue()
        ->and($kot->reaches(PrinterType::THERMAL_BILL_PRINTER))->toBeTrue()
        ->and($kot->reaches(PrinterType::LABEL))->toBeFalse()
        ->and($kot->reaches(new PrinterInfo(id: 1, name: 'Office', type: PrinterType::LASER)))->toBeFalse()
        ->and($kot->reaches(null))->toBeTrue();

    /** A server that names no printer type leaves the judgement to the server. */
    expect(TemplateDefinition::fromArray(['key' => 'pos/kot', 'label' => 'KOT'])->reaches(PrinterType::LASER))->toBeTrue();
});

it('accepts the business details every template takes on top of its own attributes', function () {
    $definition = TemplateDefinition::fromArray([
        'key' => 'pos/invoice', 'label' => 'Invoice', 'attributes' => ['heading' => 'TAX INVOICE'],
    ]);

    expect($definition->accepts('business_name'))->toBeTrue()
        ->and($definition->accepts('footer'))->toBeTrue()
        ->and($definition->accepts('nope'))->toBeFalse()
        ->and($definition->ownAttributeNames())->toBe(['heading'])
        ->and($definition->attributeNames())->toContain('business_tax_id')
        ->and($definition->validate(['business_name' => 'Avonez', 'tax_type' => 'gst']))->toBe([]);
});

it('does not refuse the shared business details locally before sending', function () {
    Http::fake([
        '*/api/templates/pos/kot' => Http::response(['key' => 'pos/kot', 'label' => 'KOT', 'attributes' => ['heading' => 'x']]),
        '*/api/templates/pos/kot/print' => Http::response(['id' => 1, 'status' => 'printed']),
    ]);

    $job = connection()->templatePrint('pos/kot', ['heading' => 'KITCHEN', 'business_name' => 'Avonez', 'footer' => 'Thank you']);

    expect($job->printed())->toBeTrue();
});

it('keeps the counts the job list reports', function () {
    Http::fake(['*/api/jobs*' => Http::response([
        'data' => [['id' => 9, 'status' => 'printed'], ['id' => 8, 'status' => 'failed']],
        'meta' => ['page' => 2, 'per_page' => 2, 'total' => 7],
    ])]);

    $page = connection()->jobPage(['per_page' => 2, 'page' => 2]);

    expect($page)->toHaveCount(2)
        ->and($page->total)->toBe(7)
        ->and($page->page)->toBe(2)
        ->and($page->lastPage())->toBe(4)
        ->and($page->hasMorePages())->toBeTrue()
        ->and($page->nextPage())->toBe(3)
        ->and($page->jobs->first()->id)->toBe(9)
        ->and(collect($page)->pluck('id')->all())->toBe([9, 8]);
});

it('tells a layout an operator turned off apart from a key the server never heard of', function () {
    Http::fake([
        '*/api/templates/pos/invoice/print' => Http::response([
            'message' => 'The pos/invoice template is turned off on this print server. Turn it back on under Layouts to print it.',
        ], 422),
        '*/api/templates/pos/nope/print' => Http::response([
            'message' => 'There is no "pos/nope" print template. Available templates: pos/kot, pos/invoice.',
        ], 422),
    ]);

    config()->set('avonez-laravel-pos-printer-client.templates.validate', false);

    $disabled = null;
    $unknown = null;

    try {
        connection()->templatePrint('pos/invoice');
    } catch (PrinterRequestFailed $e) {
        $disabled = $e;
    }

    try {
        connection()->templatePrint('pos/nope');
    } catch (PrinterRequestFailed $e) {
        $unknown = $e;
    }

    expect($disabled?->isTemplateDisabled())->toBeTrue()
        ->and($disabled?->status)->toBe(422)
        ->and($disabled?->getMessage())->toContain('Turn it back on under Layouts')
        ->and($unknown?->isTemplateDisabled())->toBeFalse();
});

it('reads a shorter template list when a layout has been withdrawn, without calling it an error', function () {
    Http::fake(['*/api/templates' => Http::response(['templates' => [
        ['key' => 'pos/kot', 'label' => 'Kitchen Order Ticket (80mm)', 'media' => 'receipt', 'printer_type' => 'pos'],
    ]])]);

    $templates = connection()->templates();

    expect($templates)->toHaveCount(1)
        ->and($templates[0]->key)->toBe('pos/kot')
        ->and(array_map(fn (TemplateDefinition $template): string => $template->key, $templates))->not->toContain('pos/invoice');
});

it('knows a POS layout by the media the server really reports', function () {
    $receipt = TemplateDefinition::fromArray(['key' => 'pos/invoice', 'label' => 'Invoice', 'media' => 'receipt']);
    $roll = TemplateDefinition::fromArray(['key' => 'pos/invoice', 'label' => 'Invoice', 'media' => 'roll']);
    $silent = TemplateDefinition::fromArray([
        'key' => 'pos/invoice', 'label' => 'Invoice',
        'page' => ['width_mm' => 80, 'height_mm' => null, 'margin_mm' => 3],
    ]);

    expect($receipt->isReceipt())->toBeTrue()
        ->and($roll->isReceipt())->toBeTrue()
        ->and($silent->isReceipt())->toBeTrue()
        ->and($receipt->isLabel())->toBeFalse()
        ->and($receipt->isDocument())->toBeFalse();
});

it('classifies a sheet of labels as a sheet, as labels, and as needing a format', function () {
    $sheet = TemplateDefinition::fromArray([
        'key' => 'a4/labels', 'label' => 'Labels (A4 sheet)', 'stock' => 'sheet',
        'page' => ['width_mm' => 210, 'height_mm' => 297, 'margin_mm' => 0],
        'attributes' => ['items' => []], 'required' => ['items'],
        'document' => 'label', 'printer_type' => 'laser', 'media' => 'label_sheet',
    ]);

    expect($sheet->isLabel())->toBeTrue()
        ->and($sheet->isDocument())->toBeTrue()
        ->and($sheet->needsLabelFormat())->toBeTrue()
        ->and($sheet->isReceipt())->toBeFalse();
});

it('reads the five layouts the print server added', function (string $key, string $media, string $printerType) {
    $definition = TemplateDefinition::fromArray([
        'key' => $key, 'label' => 'Added layout', 'media' => $media, 'printer_type' => $printerType,
        'page' => ['width_mm' => 80, 'height_mm' => $media === 'receipt' ? null : 297, 'margin_mm' => 3],
    ]);

    expect($definition->key)->toBe($key)
        ->and($definition->mediaKind)->toBe($media)
        ->and($definition->printerType)->toBe(PrinterType::from($printerType))
        ->and($definition->isReceipt())->toBe($media === 'receipt')
        ->and($definition->isLabel())->toBe($media === 'label')
        ->and($definition->isDocument())->toBe($media === 'sheet');
})->with([
    ['a4/manufacture-order', 'sheet', 'laser'],
    ['pos/manufacture-order', 'receipt', 'pos'],
    ['a4/transfer-slip', 'sheet', 'laser'],
    ['pos/transfer-slip', 'receipt', 'pos'],
    ['label/inventory-w-70-h-30-mm', 'label', 'label'],
]);

it('sends a quantity string through untouched, because the print server formats it', function () {
    Http::fake([
        '*/api/templates/pos/transfer-slip' => Http::response([
            'key' => 'pos/transfer-slip', 'label' => 'Transfer slip', 'media' => 'receipt', 'printer_type' => 'pos',
            'attributes' => ['from_name' => 'Store', 'to_name' => 'Unit 2', 'items' => []],
            'required' => ['business_name', 'document_number', 'from_name', 'to_name', 'items'],
        ]),
        '*/api/templates/pos/transfer-slip/print' => Http::response(['id' => 4, 'status' => 'printed']),
    ]);

    $attributes = [
        'from_name' => 'Store',
        'to_name' => 'Unit 2',
        'items' => [['product_name' => 'Steel rod', 'quantity' => '1000.000000', 'unit' => 'kg']],
    ];

    $definition = connection()->template('pos/transfer-slip');

    expect($definition->validate($attributes))->toBe([]);

    connection()->templatePrint('pos/transfer-slip', $attributes);

    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/print')
        && $request['attributes']['items'][0]['quantity'] === '1000.000000');
});

it('prints a label that carries no price, which no layout requires', function () {
    Http::fake([
        '*/api/templates/label/inventory-w-70-h-30-mm' => Http::response([
            'key' => 'label/inventory-w-70-h-30-mm', 'label' => 'Inventory label 70 x 30 mm',
            'media' => 'label', 'printer_type' => 'label', 'document' => 'label',
            'attributes' => ['product_name' => '', 'sku' => '', 'qr_payload' => '', 'quantity' => null, 'unit' => '', 'price' => null, 'meta_lines' => []],
            'required' => ['product_name', 'sku', 'qr_payload'],
        ]),
        '*/api/templates/label/inventory-w-70-h-30-mm/print' => Http::response(['id' => 5, 'status' => 'printed']),
    ]);

    $definition = connection()->template('label/inventory-w-70-h-30-mm');

    expect($definition->requiredAttributeNames())->toBe(['product_name', 'sku', 'qr_payload'])
        ->and($definition->requiredAttributeNames())->not->toContain('price')
        ->and($definition->requiredAttributeNames())->not->toContain('currency');

    $job = connection()->templatePrint('label/inventory-w-70-h-30-mm', [
        'product_name' => 'Steel rod', 'sku' => 'SR-12', 'qr_payload' => 'SR-12', 'quantity' => '12.500000', 'unit' => 'kg',
    ]);

    expect($job->printed())->toBeTrue();

    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/print')
        && ! array_key_exists('price', (array) $request['attributes']));
});

it('drops exactly one cached layout definition and leaves the others', function () {
    Http::fake([
        '*/api/templates/pos/kot' => Http::response(['key' => 'pos/kot', 'label' => 'KOT', 'attributes' => ['heading' => 'x']]),
        '*/api/templates/pos/invoice' => Http::response(['key' => 'pos/invoice', 'label' => 'Invoice', 'attributes' => ['heading' => 'y']]),
    ]);

    connection()->cachedTemplate('pos/kot');
    connection()->cachedTemplate('pos/invoice');
    connection()->cachedTemplate('pos/kot');
    connection()->cachedTemplate('pos/invoice');

    Http::assertSentCount(2);

    connection()->forgetTemplate('pos/kot');

    connection()->cachedTemplate('pos/kot');
    connection()->cachedTemplate('pos/invoice');

    Http::assertSentCount(3);

    connection()->forgetTemplate();

    connection()->cachedTemplate('pos/kot');
    connection()->cachedTemplate('pos/invoice');

    Http::assertSentCount(5);
});
