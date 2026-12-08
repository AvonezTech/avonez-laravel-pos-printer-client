<?php

declare(strict_types=1);

use AvonezPosPrinterClient\AvonezPosPrinterClient\Data\PrintJob;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Enums\JobStatus;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Enums\PrinterConnection as ConnectionKind;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Enums\PrinterType;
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

it('previews an uploaded file without printing it', function () {
    Http::fake(['*/api/preview' => Http::response([
        'printer' => ['id' => 1, 'name' => 'Receipt', 'type' => 'thermal_bill_printer', 'paper_width_mm' => 80],
        'file_name' => 'receipt.png',
        'pages' => ['data:image/png;base64,AAA', 'data:image/png;base64,BBB'],
    ])]);

    $preview = connection()->preview(UploadedFile::fake()->image('receipt.png'));

    expect($preview->pageCount())->toBe(2)
        ->and($preview->firstPage())->toBe('data:image/png;base64,AAA')
        ->and($preview->printer?->name)->toBe('Receipt')
        ->and($preview->fileName)->toBe('receipt.png');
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
        ->and($templates[0]->attributeNames())->toBe(['heading', 'items'])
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

it('previews a template as images at a printer width', function () {
    config()->set('avonez-laravel-pos-printer-client.templates.validate', false);
    Http::fake(['*/api/templates/pos/kot/image' => Http::response([
        'template' => 'pos/kot',
        'page' => ['width_mm' => 80, 'height_mm' => null, 'margin_mm' => 3],
        'printer' => ['id' => 1, 'name' => 'Receipt', 'type' => 'thermal_bill_printer', 'paper_width_mm' => 80],
        'pages' => ['data:image/png;base64,AAA'],
    ])]);

    $preview = connection()->templateImage('pos/kot', ['heading' => 'KITCHEN'], printer: 'Receipt', width: 576);

    expect($preview->template)->toBe('pos/kot')
        ->and($preview->pageCount())->toBe(1)
        ->and($preview->page?->widthMm)->toBe(80.0);

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && $request['width'] === 576 && $request['printer'] === 'Receipt');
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
