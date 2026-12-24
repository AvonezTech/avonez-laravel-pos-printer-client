<?php

declare(strict_types=1);

use AvonezPosPrinterClient\AvonezPosPrinterClient\AvonezPosPrinterClient;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Models\PrinterDevice;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Tests\Fixtures\Branch;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Workbench\App\Models\User;

/**
 * The devices endpoint exists so a terminal's browser can reach a print server
 * the application server cannot. It therefore hands out bearer tokens, and
 * these tests pin down who may read them.
 */
beforeEach(function () {
    /**
     * The package guards these routes with web + auth by default, which is the
     * configuration under test here: every case below signs in first, and one
     * case checks that an anonymous request gets nothing.
     */
    $this->actingAs(new User(['name' => 'Till operator']));
});

function pairFor(Branch $branch): PrinterDevice
{
    AvonezPosPrinterClient::resolveOwnerUsing(fn (): Branch => $branch);

    return app(AvonezPosPrinterClient::class)->register(
        'posprint://setup?url=http%3A%2F%2F192.168.1.92%3A9123&token=secret-token',
        name: 'Front counter',
        printers: [['id' => 1, 'name' => 'Receipt', 'type' => 'thermal_bill_printer', 'paper_width_mm' => 80, 'is_default' => true]],
    );
}

it('registers the package routes', function () {
    expect(Route::has('avonez-pos-printer.devices.index'))->toBeTrue()
        ->and(Route::has('avonez-pos-printer.devices.store'))->toBeTrue()
        ->and(Route::has('avonez-pos-printer.devices.show'))->toBeTrue()
        ->and(Route::has('avonez-pos-printer.devices.sync'))->toBeTrue()
        ->and(Route::has('avonez-pos-printer.script'))->toBeTrue();
});

it('gives the browser the address, token and printers of the owner devices', function () {
    /** @var Branch $branch */
    $branch = Branch::query()->create(['name' => 'Main']);
    pairFor($branch);

    $response = $this->getJson(route('avonez-pos-printer.devices.index'));

    $response->assertOk()
        ->assertJsonPath('devices.0.name', 'Front counter')
        ->assertJsonPath('devices.0.url', 'http://192.168.1.92:9123')
        ->assertJsonPath('devices.0.token', 'secret-token')
        ->assertJsonPath('devices.0.printers.0.name', 'Receipt')
        ->assertJsonPath('devices.0.printers.0.remote_id', 1)
        ->assertJsonPath('roles.kot', 'Kitchen order ticket');
});

it('tells browsers and proxies never to store the token', function () {
    /** @var Branch $branch */
    $branch = Branch::query()->create(['name' => 'Main']);
    pairFor($branch);

    $this->getJson(route('avonez-pos-printer.devices.index'))
        ->assertOk()
        ->assertHeader('Cache-Control', 'must-revalidate, no-cache, no-store, private');
});

it('shows one owner nothing of another owner devices', function () {
    /** @var Branch $theirs */
    $theirs = Branch::query()->create(['name' => 'Theirs']);
    $hidden = pairFor($theirs);

    /** @var Branch $mine */
    $mine = Branch::query()->create(['name' => 'Mine']);
    AvonezPosPrinterClient::resolveOwnerUsing(fn (): Branch => $mine);

    $this->getJson(route('avonez-pos-printer.devices.index'))
        ->assertOk()
        ->assertJsonPath('devices', []);

    $this->getJson(route('avonez-pos-printer.devices.show', $hidden->id))
        ->assertNotFound();
});

it('explains itself when the application has not named an owner', function () {
    $this->getJson(route('avonez-pos-printer.devices.index'))
        ->assertStatus(409)
        ->assertJsonPath('message', fn (string $message): bool => str_contains($message, 'owner resolver'));
});

it('returns one device with its token', function () {
    /** @var Branch $branch */
    $branch = Branch::query()->create(['name' => 'Main']);
    $device = pairFor($branch);

    $this->getJson(route('avonez-pos-printer.devices.show', $device->id))
        ->assertOk()
        ->assertJsonPath('token', 'secret-token');
});

it('pairs a device from a payload the browser scanned', function () {
    /** @var Branch $branch */
    $branch = Branch::query()->create(['name' => 'Main']);
    AvonezPosPrinterClient::resolveOwnerUsing(fn (): Branch => $branch);

    $this->postJson(route('avonez-pos-printer.devices.store'), [
        'payload' => 'posprint://setup?url=http%3A%2F%2F10.0.0.7%3A9123&token=fresh-token',
        'name' => 'Bar counter',
        'printers' => [['id' => 3, 'name' => 'Bar', 'type' => 'thermal_bill_printer', 'paper_width_mm' => 58, 'is_default' => true]],
    ])
        ->assertCreated()
        ->assertJsonPath('name', 'Bar counter')
        ->assertJsonPath('url', 'http://10.0.0.7:9123')
        ->assertJsonPath('printers.0.name', 'Bar');

    expect(PrinterDevice::query()->count())->toBe(1);
});

it('rejects a payload that is not a pairing code', function () {
    /** @var Branch $branch */
    $branch = Branch::query()->create(['name' => 'Main']);
    AvonezPosPrinterClient::resolveOwnerUsing(fn (): Branch => $branch);

    $this->postJson(route('avonez-pos-printer.devices.store'), ['payload' => 'https://example.com'])
        ->assertStatus(422)
        ->assertJsonPath('message', fn (string $message): bool => str_contains($message, 'posprint://setup'));
});

it('rejects a printer list the print server could not have sent', function () {
    /** @var Branch $branch */
    $branch = Branch::query()->create(['name' => 'Main']);
    AvonezPosPrinterClient::resolveOwnerUsing(fn (): Branch => $branch);

    $this->postJson(route('avonez-pos-printer.devices.store'), [
        'payload' => 'posprint://setup?url=http%3A%2F%2F10.0.0.7%3A9123&token=t',
        'printers' => [['id' => 'not-an-id', 'name' => '']],
    ])->assertStatus(422);
});

it('stores the printer list a browser read from a device', function () {
    /** @var Branch $branch */
    $branch = Branch::query()->create(['name' => 'Main']);
    $device = pairFor($branch);

    $this->postJson(route('avonez-pos-printer.devices.sync', $device->id), [
        'printers' => [
            ['id' => 1, 'name' => 'Receipt renamed', 'type' => 'thermal_bill_printer', 'paper_width_mm' => 80],
            ['id' => 9, 'name' => 'Kitchen', 'type' => 'thermal_bill_printer', 'paper_width_mm' => 80],
        ],
    ])
        ->assertOk()
        ->assertJsonCount(2, 'printers');

    expect($device->fresh()?->printers()->where('is_active', true)->pluck('name')->sort()->values()->all())
        ->toBe(['Kitchen', 'Receipt renamed']);
});

it('refuses to sync a device belonging to another owner', function () {
    /** @var Branch $theirs */
    $theirs = Branch::query()->create(['name' => 'Theirs']);
    $hidden = pairFor($theirs);

    /** @var Branch $mine */
    $mine = Branch::query()->create(['name' => 'Mine']);
    AvonezPosPrinterClient::resolveOwnerUsing(fn (): Branch => $mine);

    $this->postJson(route('avonez-pos-printer.devices.sync', $hidden->id), [
        'printers' => [['id' => 1, 'name' => 'Theirs']],
    ])->assertNotFound();
});

it('enforces a configured ability on top of being signed in', function () {
    /** @var Branch $branch */
    $branch = Branch::query()->create(['name' => 'Main']);
    pairFor($branch);

    config()->set('avonez-laravel-pos-printer-client.routes.ability', 'manage-printers');
    Gate::define('manage-printers', fn (): bool => false);

    $this->getJson(route('avonez-pos-printer.devices.index'))->assertForbidden();
});

it('allows the request when the configured ability passes', function () {
    /** @var Branch $branch */
    $branch = Branch::query()->create(['name' => 'Main']);
    pairFor($branch);

    config()->set('avonez-laravel-pos-printer-client.routes.ability', 'manage-printers');
    Gate::define('manage-printers', fn (): bool => true);

    $this->getJson(route('avonez-pos-printer.devices.index'))->assertOk();
});

it('gives an anonymous visitor no devices and no tokens', function () {
    /** @var Branch $branch */
    $branch = Branch::query()->create(['name' => 'Main']);
    pairFor($branch);

    auth()->forgetGuards();

    $this->getJson(route('avonez-pos-printer.devices.index'))->assertUnauthorized();
});

it('serves the browser client without a login, since it holds no secrets', function () {
    $response = $this->get(route('avonez-pos-printer.script'));

    $response->assertOk();

    expect($response->headers->get('Content-Type'))->toContain('javascript')
        ->and($response->streamedContent())->toContain('class PosPrinterClient');
});

it('keeps the label and page media a browser read, not just the roll width', function () {
    /** @var Branch $branch */
    $branch = Branch::query()->create(['name' => 'Main']);
    $device = pairFor($branch);

    $this->postJson(route('avonez-pos-printer.devices.sync', $device->id), [
        'printers' => [
            ['id' => 1, 'name' => 'Counter', 'type' => 'pos', 'paper_width_mm' => 80, 'is_default' => true],
            ['id' => 2, 'name' => 'Labels', 'type' => 'label', 'label_width_mm' => 70, 'label_height_mm' => 30],
            ['id' => 3, 'name' => 'Office', 'type' => 'laser', 'page_size' => 'a4'],
        ],
    ])->assertOk()->assertJsonCount(3, 'printers');

    $printers = $device->fresh()?->printers()->orderBy('remote_id')->get();

    expect($printers?->get(1)->label_width_mm)->toBe(70.0)
        ->and($printers?->get(1)->label_height_mm)->toBe(30.0)
        ->and($printers?->get(2)->page_size)->toBe('a4')
        ->and($printers?->get(0)->paper_width_mm)->toBe(80);
});
