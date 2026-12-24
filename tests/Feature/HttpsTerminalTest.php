<?php

declare(strict_types=1);

use AvonezPosPrinterClient\AvonezPosPrinterClient\AvonezPosPrinterClient;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Data\TemplateDefinition;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Exceptions\PrinterRequestFailed;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Models\PrinterDevice;
use AvonezPosPrinterClient\AvonezPosPrinterClient\PrinterConnection;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Support\BrowserAddress;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Support\SetupCode;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Tests\Fixtures\Branch;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Workbench\App\Models\User;

/**
 * Behaviour added for HTTPS terminals talking to a plain-HTTP LAN print server:
 * candidate addresses, a stored browser address, a local job log, and
 * attribute validation against the cached template definition.
 */
function stationFor(Branch $branch, string $payload = 'posprint://setup?url=http%3A%2F%2F192.168.1.92%3A9123&token=secret-token'): PrinterDevice
{
    AvonezPosPrinterClient::resolveOwnerUsing(fn (): Branch => $branch);

    return app(AvonezPosPrinterClient::class)->register($payload, name: 'Front counter');
}

it('puts loopback aliases ahead of a blocked LAN address on a secure page', function () {
    expect(BrowserAddress::candidates('http://192.168.1.92:9123'))->toBe([
        'http://localhost:9123',
        'http://127.0.0.1:9123',
        'http://192.168.1.92:9123',
    ]);
});

it('keeps the preferred address first and the declared order on an insecure page', function () {
    expect(BrowserAddress::candidates('http://192.168.1.92:9123', 'http://localhost:9999', pageIsSecure: false))->toBe([
        'http://localhost:9999',
        'http://localhost:9123',
        'http://127.0.0.1:9123',
        'http://192.168.1.92:9123',
    ]);
});

it('does not derive loopback aliases for an https print server', function () {
    expect(BrowserAddress::candidates('https://printer.example.com'))->toBe(['https://printer.example.com']);
});

it('knows which addresses a secure page cannot fetch', function () {
    expect(BrowserAddress::isBlockedOnSecurePage('http://192.168.1.92:9123'))->toBeTrue()
        ->and(BrowserAddress::isBlockedOnSecurePage('http://localhost:9123'))->toBeFalse()
        ->and(BrowserAddress::isBlockedOnSecurePage('http://[::1]:9123'))->toBeFalse()
        ->and(BrowserAddress::isBlockedOnSecurePage('https://192.168.1.92'))->toBeFalse();
});

it('stores a browser address apart from the paired one and lists candidates', function () {
    $device = stationFor(Branch::query()->create(['name' => 'Main']));

    $device->browser_url = 'http://localhost:9123/';
    $device->save();

    expect($device->fresh()->base_url)->toBe('http://192.168.1.92:9123')
        ->and($device->fresh()->browser_url)->toBe('http://localhost:9123')
        ->and($device->browserUrls())->toBe(['http://localhost:9123', 'http://127.0.0.1:9123', 'http://192.168.1.92:9123']);

    $device->browser_url = '  ';

    expect($device->browser_url)->toBeNull();
});

it('registers a browser address given explicitly or carried by the code, and keeps it on re-pairing', function () {
    $branch = Branch::query()->create(['name' => 'Main']);
    $client = app(AvonezPosPrinterClient::class);
    AvonezPosPrinterClient::resolveOwnerUsing(fn (): Branch => $branch);

    $device = $client->register('posprint://setup?url=http%3A%2F%2F192.168.1.92%3A9123&token=a', browserUrl: 'http://localhost:9123');

    expect($device->browser_url)->toBe('http://localhost:9123');

    $again = $client->register('posprint://setup?url=http%3A%2F%2F192.168.1.92%3A9123&token=b');

    expect($again->browser_url)->toBe('http://localhost:9123');

    $fromCode = $client->register('posprint://setup?url=http%3A%2F%2F10.0.0.9%3A9123&local=http%3A%2F%2F127.0.0.1%3A9123&token=c');

    expect($fromCode->browser_url)->toBe('http://127.0.0.1:9123');
});

it('reads and writes the optional local address of a pairing code', function () {
    $code = SetupCode::parse('posprint://setup?url=http%3A%2F%2F192.168.1.92%3A9123&local=http%3A%2F%2Flocalhost%3A9123&token=abc');

    expect($code->localUrl)->toBe('http://localhost:9123')
        ->and($code->toUri())->toBe('posprint://setup?url=http%3A%2F%2F192.168.1.92%3A9123&local=http%3A%2F%2Flocalhost%3A9123&token=abc')
        ->and(SetupCode::parse('posprint://setup?url=http%3A%2F%2F10.0.0.5&local=nonsense&token=abc')->localUrl)->toBeNull()
        ->and(SetupCode::looksLikeSetupPayload('posprint://setup?x=1'))->toBeTrue();
});

it('exposes the browser address and candidates to the browser payload', function () {
    $device = stationFor(Branch::query()->create(['name' => 'Main']));

    $payload = $device->toBrowserPayload();

    expect($payload['browser_url'])->toBeNull()
        ->and($payload['urls'])->toContain('http://localhost:9123');
});

it('records and lists the jobs a browser reports', function () {
    $this->actingAs(new User(['name' => 'Till operator']));
    $device = stationFor(Branch::query()->create(['name' => 'Main']));

    $this->postJson(route('avonez-pos-printer.devices.jobs.store', $device->id), [
        'printer' => 'Receipt', 'template' => 'pos/kot', 'status' => 'printed', 'copies' => 2, 'remote_id' => '41',
    ])->assertCreated()->assertJsonPath('status', 'printed');

    $this->getJson(route('avonez-pos-printer.devices.jobs.index', $device->id))
        ->assertOk()
        ->assertJsonPath('jobs.0.template', 'pos/kot')
        ->assertJsonPath('jobs.0.remote_id', '41');

    expect($device->jobs()->count())->toBe(1);
});

it('rejects a job with an unknown status or for another owner', function () {
    $this->actingAs(new User(['name' => 'Till operator']));
    $device = stationFor(Branch::query()->create(['name' => 'Main']));

    $this->postJson(route('avonez-pos-printer.devices.jobs.store', $device->id), ['status' => 'exploded'])
        ->assertUnprocessable();

    AvonezPosPrinterClient::resolveOwnerUsing(fn (): Branch => Branch::query()->create(['name' => 'Other']));

    $this->postJson(route('avonez-pos-printer.devices.jobs.store', $device->id), ['status' => 'printed'])
        ->assertNotFound();
});

it('logs a role print server-side', function () {
    $branch = Branch::query()->create(['name' => 'Main']);
    $device = stationFor($branch);
    $client = app(AvonezPosPrinterClient::class);
    $client->assign('kot', $device);

    Http::fake([
        '*/api/templates/pos/kot' => Http::response(['key' => 'pos/kot', 'label' => 'KOT', 'attributes' => ['heading' => 'x']]),
        '*/api/templates/pos/kot/print' => Http::response(['id' => 9, 'status' => 'printed', 'printer_name' => 'Receipt']),
    ]);

    $client->printTemplateFor('kot', 'pos/kot', ['heading' => 'Hi']);

    expect($device->jobs()->first())
        ->template->toBe('pos/kot')
        ->role->toBe('kot')
        ->remote_id->toBe('9')
        ->printer->toBe('Receipt');
});

it('logs a failed server-side print and rethrows', function () {
    $branch = Branch::query()->create(['name' => 'Main']);
    $device = stationFor($branch);
    $client = app(AvonezPosPrinterClient::class);
    $client->assign('kot', $device);

    Http::fake([
        '*/api/templates/pos/kot' => Http::response([]),
        '*/api/templates/pos/kot/print' => Http::response(['message' => 'Printer is offline.'], 500),
    ]);

    expect(fn () => $client->printTemplateFor('kot', 'pos/kot'))->toThrow(PrinterRequestFailed::class);
    expect($device->jobs()->first()->status->value)->toBe('failed');
});

it('describes a template by its declared attributes, required names and item keys', function () {
    $definition = TemplateDefinition::fromArray([
        'key' => 'pos/receipt',
        'label' => 'Receipt',
        'attributes' => ['heading' => 'ACME', 'items' => [['name' => 'Tea', 'qty' => 1, 'price' => 2]]],
        'required' => ['items'],
    ]);

    expect($definition->ownAttributeNames())->toBe(['heading', 'items'])
        ->and($definition->requiredAttributeNames())->toBe(['items'])
        ->and($definition->itemKeys())->toBe(['name', 'qty', 'price'])
        ->and($definition->validate(['heading' => 'x', 'paper' => 'a4', 'totals' => []]))->toBe(['paper', 'totals'])
        ->and($definition->validate(['heading' => 'x']))->toBe([]);

    expect(TemplateDefinition::fromArray(['key' => 'a', 'attributes' => []])->requiredAttributeNames())->toBe([]);
});

function validatingConnection(): PrinterConnection
{
    return new PrinterConnection(baseUrl: 'http://192.168.1.92:9123', token: 't');
}

it('refuses undeclared attributes before sending the print', function () {
    Http::fake([
        '*/api/templates/pos/kot' => Http::response(['key' => 'pos/kot', 'label' => 'KOT', 'attributes' => ['heading' => 'x']]),
    ]);

    try {
        validatingConnection()->templatePrint('pos/kot', ['heading' => 'a', 'paper' => 'b']);
        $this->fail('Expected the undeclared attribute to be refused.');
    } catch (PrinterRequestFailed $e) {
        expect($e->getMessage())->toContain('paper')->toContain('heading')
            ->and($e->status)->toBe(422);
    }

    Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/print'));
});

it('fetches a template definition once and serves it from the cache', function () {
    Http::fake([
        '*/api/templates/pos/kot' => Http::response(['key' => 'pos/kot', 'label' => 'KOT', 'attributes' => ['heading' => 'x']]),
        '*/api/templates/pos/kot/print' => Http::response(['id' => 1, 'status' => 'printed']),
    ]);

    validatingConnection()->templatePrint('pos/kot', ['heading' => 'a']);
    validatingConnection()->templatePrint('pos/kot', ['heading' => 'b']);

    Http::assertSentCount(3);
});

it('looks again before refusing, in case the server was upgraded since the definition was cached', function () {
    Http::fake([
        '*/api/templates/pos/kot' => Http::sequence()
            ->push(['key' => 'pos/kot', 'label' => 'KOT', 'attributes' => ['heading' => 'x']])
            ->push(['key' => 'pos/kot', 'label' => 'KOT', 'attributes' => ['heading' => 'x', 'table' => '']]),
        '*/api/templates/pos/kot/print' => Http::response(['id' => 1, 'status' => 'printed']),
    ]);

    validatingConnection()->templatePrint('pos/kot', ['heading' => 'a']);

    expect(validatingConnection()->templatePrint('pos/kot', ['table' => '4'])->printed())->toBeTrue();
});

it('skips validation when switched off in config', function () {
    config()->set('avonez-laravel-pos-printer-client.templates.validate', false);

    Http::fake(['*/api/templates/pos/kot/print' => Http::response(['id' => 1, 'status' => 'printed'])]);

    validatingConnection()->templatePrint('pos/kot', ['anything' => 'goes']);

    Http::assertSentCount(1);
});

it('offers the cached definition through the manager', function () {
    $device = stationFor(Branch::query()->create(['name' => 'Main']));

    Http::fake(['*/api/templates/pos/kot' => Http::response(['key' => 'pos/kot', 'label' => 'KOT', 'attributes' => ['heading' => 'x']])]);

    $manager = app(AvonezPosPrinterClient::class);

    expect($manager->template('pos/kot', $device)->ownAttributeNames())->toBe(['heading'])
        ->and($manager->template('pos/kot', $device)->label)->toBe('KOT');

    Http::assertSentCount(1);
});
