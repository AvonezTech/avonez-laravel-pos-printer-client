<?php

declare(strict_types=1);

use AvonezPosPrinterClient\AvonezPosPrinterClient\Data\LayoutDefinition;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Enums\PrinterType;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Exceptions\PrinterRequestFailed;
use AvonezPosPrinterClient\AvonezPosPrinterClient\PrinterConnection;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * Layouts as stored data: what /api/layouts answers, and what this package
 * sends it. The payloads below are the shapes the print server returns, so a
 * change in its contract shows up as a failure here.
 */
function layoutServer(): PrinterConnection
{
    return new PrinterConnection(
        baseUrl: 'http://192.168.1.92:9123',
        token: 'pairing-token',
        apiPrefix: '/api',
    );
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function layoutPayload(array $overrides = []): array
{
    return [
        'key' => 'pos/invoice',
        'origin' => 'built-in',
        'label' => 'Invoice (80mm)',
        'media' => 'receipt',
        'document' => 'invoice',
        'editable' => true,
        'built_in' => true,
        'enabled' => true,
        'hidden' => false,
        'updated_at' => null,
        'definition' => ['key' => 'pos/invoice', 'media' => 'receipt', 'blocks' => []],
        ...$overrides,
    ];
}

it('lists every layout the server holds, turned off and hidden ones included', function () {
    Http::fake(['*/api/layouts' => Http::response(['layouts' => [
        layoutPayload(),
        layoutPayload(['key' => 'pos/kot', 'label' => 'KOT', 'document' => 'kot', 'enabled' => false]),
        layoutPayload([
            'key' => 'a4/transfer-slip', 'label' => 'Transfer slip', 'media' => 'sheet',
            'document' => 'transfer-slip', 'origin' => 'override', 'hidden' => true,
            'updated_at' => '2026-12-26T09:30:00.000Z',
        ]),
        layoutPayload([
            'key' => 'label/bin-tag', 'label' => 'Bin tag', 'media' => 'label', 'document' => 'label',
            'origin' => 'custom', 'built_in' => false,
        ]),
    ]])]);

    [$invoice, $kot, $transfer, $tag] = layoutServer()->layouts();

    expect($invoice)->toBeInstanceOf(LayoutDefinition::class)
        ->and($invoice->key)->toBe('pos/invoice')
        ->and($invoice->isShipped())->toBeTrue()
        ->and($invoice->enabled)->toBeTrue()
        ->and($invoice->printerType())->toBe(PrinterType::POS)
        ->and($invoice->definition['blocks'])->toBe([])
        ->and($kot->enabled)->toBeFalse()
        ->and($kot->hidden)->toBeFalse()
        ->and($transfer->isReplaced())->toBeTrue()
        ->and($transfer->hidden)->toBeTrue()
        ->and($transfer->printerType())->toBe(PrinterType::LASER)
        ->and($transfer->updatedAt?->year)->toBe(2026)
        ->and($tag->isOwn())->toBeTrue()
        ->and($tag->builtIn)->toBeFalse()
        ->and($tag->printerType())->toBe(PrinterType::LABEL);

    Http::assertSent(fn (Request $request): bool => $request->url() === 'http://192.168.1.92:9123/api/layouts'
        && $request->header('Authorization') === ['Bearer pairing-token']);
});

it('reads one layout as two path segments, definition and all', function () {
    Http::fake(['*/api/layouts/pos/invoice' => Http::response(layoutPayload())]);

    $layout = layoutServer()->layout('pos/invoice');

    expect($layout->label)->toBe('Invoice (80mm)')
        ->and($layout->media)->toBe('receipt')
        ->and($layout->definition)->toHaveKey('blocks');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'http://192.168.1.92:9123/api/layouts/pos/invoice');
});

it('reads a layout correctly from a print server that predates the two switches', function () {
    $layout = LayoutDefinition::fromArray([
        'key' => 'pos/invoice', 'label' => 'Invoice', 'origin' => 'built-in', 'media' => 'receipt',
    ]);

    expect($layout->enabled)->toBeTrue()
        ->and($layout->hidden)->toBeFalse()
        ->and($layout->builtIn)->toBeTrue()
        ->and($layout->updatedAt)->toBeNull()
        ->and($layout->definition)->toBe([])
        ->and($layout->toArray()['enabled'])->toBeTrue();
});

it('creates a layout, and replaces a shipped one under its own key', function () {
    Http::fake([
        '*/api/layouts/label/bin-tag' => Http::response(layoutPayload(['key' => 'label/bin-tag', 'origin' => 'custom', 'built_in' => false]), 201),
        '*/api/layouts' => Http::response(layoutPayload(['origin' => 'override']), 200),
    ]);

    $definition = ['key' => 'pos/invoice', 'label' => 'Invoice (80mm)', 'media' => 'receipt', 'blocks' => []];

    $created = layoutServer()->saveLayout(['key' => 'label/bin-tag', 'media' => 'label', 'blocks' => []], 'label/bin-tag');
    $replaced = layoutServer()->saveLayout($definition);

    expect($created->isOwn())->toBeTrue()
        ->and($replaced->isReplaced())->toBeTrue();

    Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT'
        && $request->url() === 'http://192.168.1.92:9123/api/layouts/label/bin-tag'
        && $request['definition']['key'] === 'label/bin-tag');

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->url() === 'http://192.168.1.92:9123/api/layouts'
        && $request['definition'] === $definition);
});

it('lets the server say why a definition is refused, rather than judging it here', function () {
    Http::fake(['*/api/layouts' => Http::response([
        'message' => 'The pos/invoice layout is in use: put back the "subtotal" attribute its callers send.',
    ], 422)]);

    layoutServer()->saveLayout(['key' => 'pos/invoice', 'media' => 'receipt', 'blocks' => []]);
})->throws(PrinterRequestFailed::class, 'put back the "subtotal" attribute');

it('deletes a layout of its own and reverts a replaced one', function () {
    Http::fake([
        '*/api/layouts/label/bin-tag' => Http::response(['key' => 'label/bin-tag', 'deleted' => true, 'reverted_to_built_in' => false, 'remains' => false]),
        '*/api/layouts/pos/kot' => Http::response(['key' => 'pos/kot', 'deleted' => false, 'reverted_to_built_in' => false, 'remains' => true]),
    ]);

    expect(layoutServer()->deleteLayout('label/bin-tag'))->toBeTrue()
        ->and(layoutServer()->deleteLayout('pos/kot'))->toBeFalse();

    Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE'
        && $request->url() === 'http://192.168.1.92:9123/api/layouts/label/bin-tag');
});

it('sends only the switches it was given, because an omitted one means unchanged', function () {
    Http::fake(['*/api/layouts/pos/invoice/state' => Http::response(layoutPayload(['enabled' => false]))]);

    $layout = layoutServer()->setLayoutState('pos/invoice', enabled: false);

    expect($layout->enabled)->toBeFalse();

    Http::assertSent(fn (Request $request): bool => $request->url() === 'http://192.168.1.92:9123/api/layouts/pos/invoice/state'
        && $request->data() === ['enabled' => false]);

    layoutServer()->setLayoutState('pos/invoice', hidden: true);

    Http::assertSent(fn (Request $request): bool => $request->data() === ['hidden' => true]);

    layoutServer()->setLayoutState('pos/invoice', enabled: true, hidden: false);

    Http::assertSent(fn (Request $request): bool => $request->data() === ['enabled' => true, 'hidden' => false]);
});

it('exports a chosen set of layouts, and a whole one by what to include', function () {
    Http::fake(['*/api/layouts/export*' => Http::response([
        'version' => 1,
        'exported_at' => '2026-12-26T09:30:00.000Z',
        'include' => 'chosen',
        'layouts' => [['key' => 'a4/invoice', 'media' => 'sheet', 'blocks' => []]],
    ])]);

    $bundle = layoutServer()->exportLayouts(['a4/invoice', 'pos/invoice']);

    expect($bundle['layouts'])->toBeArray()
        ->and($bundle['layouts'])->toHaveCount(1)
        ->and($bundle['version'])->toBe(1);

    Http::assertSent(fn (Request $request): bool => ($request->data()['keys'] ?? null) === 'a4/invoice,pos/invoice');

    layoutServer()->exportLayouts(include: 'all');

    Http::assertSent(fn (Request $request): bool => ($request->data()['include'] ?? null) === 'all'
        && ! array_key_exists('keys', (array) $request->data()));
});

it('reports what a bundle holds without saving any of it', function () {
    Http::fake(['*/api/layouts/import*' => Http::response(['layouts' => [
        ['key' => 'a4/invoice', 'label' => 'Invoice (A4)', 'media' => 'sheet', 'enabled' => true, 'hidden' => false,
            'known' => true, 'built_in' => true, 'replaces' => 'Invoice (A4)', 'same' => false],
        ['key' => 'label/bin-tag', 'label' => 'Bin tag', 'media' => 'label', 'enabled' => false, 'hidden' => false,
            'known' => false, 'built_in' => false, 'replaces' => null, 'same' => false],
    ]])]);

    $bundle = ['version' => 1, 'layouts' => [['key' => 'a4/invoice'], ['key' => 'label/bin-tag']]];

    $report = layoutServer()->inspectLayoutBundle($bundle);

    expect($report)->toHaveCount(2)
        ->and($report[0]['known'])->toBeTrue()
        ->and($report[0]['replaces'])->toBe('Invoice (A4)')
        ->and($report[1]['known'])->toBeFalse();

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/api/layouts/import?inspect=1')
        && $request['bundle'] === $bundle
        && ! array_key_exists('mode', (array) $request->data()));
});

it('imports only the layouts it was asked for', function () {
    Http::fake(['*/api/layouts/import' => Http::response([
        'imported' => ['a4/invoice'], 'saved' => ['a4/invoice'], 'mode' => 'merge',
    ])]);

    $bundle = ['version' => 1, 'layouts' => [['key' => 'a4/invoice'], ['key' => 'label/bin-tag']]];

    $result = layoutServer()->importLayouts($bundle, keys: ['a4/invoice']);

    expect($result['imported'])->toBe(['a4/invoice'])
        ->and($result['mode'])->toBe('merge');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'http://192.168.1.92:9123/api/layouts/import'
        && $request['bundle'] === $bundle
        && $request['mode'] === 'merge'
        && $request['keys'] === ['a4/invoice']);
});

it('replaces the saved set when asked to, rather than adding to it', function () {
    Http::fake(['*/api/layouts/import' => Http::response(['imported' => [], 'saved' => [], 'mode' => 'replace'])]);

    layoutServer()->importLayouts(['version' => 1, 'layouts' => []], mode: 'replace');

    Http::assertSent(fn (Request $request): bool => $request['mode'] === 'replace'
        && ! array_key_exists('keys', (array) $request->data()));
});

it('puts the shipped layouts back and turns them all on', function () {
    Http::fake(['*/api/layouts/reset' => Http::response(['reset' => true, 'layouts' => ['pos/invoice', 'a4/invoice']])]);

    $result = layoutServer()->resetLayouts();

    expect($result['reset'])->toBeTrue()
        ->and($result['layouts'])->toContain('pos/invoice');

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->url() === 'http://192.168.1.92:9123/api/layouts/reset');
});
