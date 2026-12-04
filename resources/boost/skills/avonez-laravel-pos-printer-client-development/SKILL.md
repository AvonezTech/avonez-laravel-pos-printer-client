---
name: avonez-laravel-pos-printer-client-development
description: >
  Configure and apply the Avonez Laravel Pos Printer Client package in Laravel applications:
  pair POS print servers by QR code, store printers and role assignments per owner, and
  print receipts, labels and documents from the browser or the server.
license: MIT
metadata:
  author: AvonezTech
---

# Avonez Laravel Pos Printer Client

Use this skill when a Laravel application needs to integrate the Avonez Laravel Pos
Printer Client package.

## Primary Goal

- apply the `avonez-tech/avonez-laravel-pos-printer-client` package's public API in the
  smallest correct way

## The one constraint that shapes every decision

The print server answers **only on its own local network**. A hosted Laravel application
cannot reach it.

- printing and pairing run in the **browser**, through the package's JavaScript client
- Laravel **stores** what the browser found: stations, printers, role assignments
- server-side printing works only where the app shares the printers' network

Never write server-side printing into a hosted request path and expect it to work. It
raises `PrinterUnreachable`, which is the normal answer off-network, not a bug.

## Workflow

### 1. Inspect the Laravel app context

- confirm the app is a Laravel project
- find the model that owns printers (branch, outlet, organisation) and how the current one
  is known at run time
- find the POS screens that will print

### 2. Install and migrate

```bash
composer require avonez-tech/avonez-laravel-pos-printer-client
php artisan vendor:publish --tag="avonez-laravel-pos-printer-client-migrations"
php artisan migrate
```

### 3. Register an owner resolver — required

Every station belongs to an owner, which only the application knows. Without a resolver,
any owner-scoped call throws `OwnerNotResolvable`.

```php
use AvonezPosPrinterClient\AvonezPosPrinterClient\Facades\AvonezPosPrinterClient;

// In a service provider's boot():
AvonezPosPrinterClient::resolveOwnerUsing(fn () => auth()->user()?->branch);
```

Or implement `Contracts\ResolvesPrinterOwner` and set
`AVONEZ_POS_PRINTER_OWNER_RESOLVER` to that class.

### 4. Pair a station and assign roles

```blade
<livewire:avonez-pos-printer.scan-printer />
<livewire:avonez-pos-printer.printer-devices />
```

Aliases use dots, not `::` — Livewire reads `::` as a component namespace. Camera scanning
needs HTTPS or `localhost`; both components offer pasting the code by hand otherwise.

An HTTPS page cannot fetch a plain-HTTP LAN print server (mixed content); only
`localhost`, `127.0.0.1` and `[::1]` are exempt. The package reports this as
`PosPrinterError.isBlocked` / `verify()` reason `blocked`, not as "unreachable". Use the
print server's `http://localhost:<port>` on its own machine, or serve it over HTTPS. A device
keeps that address apart from the paired one in `browser_url`, and
`PosPrinterClient.connectFirstReachable(addressesFor(device.url, { preferred: device.browser_url }), device.token)`
(or `$device->browserUrls()`) returns the candidates in the right order.

To pair without the component:

```php
AvonezPosPrinterClient::register($scannedPayload, name: 'Front counter');
```

A role can name a printer, or a printer *type* and let the print server pick:

```php
AvonezPosPrinterClient::assign('kot', $device, $printer, copies: 2);
AvonezPosPrinterClient::assign('receipt', $device, type: 'thermal_bill_printer');
```

### 5. Print from the browser

```js
import { PosPrinterClient, fetchDevices } from '/avonez-pos-printer/avonez-pos-printer.js';

const { devices } = await fetchDevices();            // authenticated, owner-scoped
const printer = PosPrinterClient.fromDevice(devices[0]);

const job = await printer.templatePrintForRole(devices[0].roles.kot, 'pos/kot', {
    heading: 'KITCHEN ORDER',
    table: 'T-04',
});
```

Other calls: `health()`, `verify()`, `printers()`, `print(file, opts)`,
`preview(file, opts)`, `job(id)`, `templates()`, `template(key)`, `templatePrint()`,
`templateImage()` (PNG data URIs for preview), `templatePdf()` (Blob),
`templateReceipt()`, `printTemplateInBrowser()`.

### 6. Print from the server only where the network allows

```php
$job = AvonezPosPrinterClient::printTemplateFor('kot', 'pos/kot', ['table' => 'T-04']);

$printer = AvonezPosPrinterClient::for($device);
$printer->health()->ok;
$printer->templatePdf('a4/estimate', ['document_number' => 'EST-1']);
```

Ask for a layout's accepted attributes with `AvonezPosPrinterClient::template($key)`
(cached per server) instead of guessing: the server rejects an undeclared attribute with a 422,
so the package checks `$definition->validate($attributes)` and throws before sending. An
attribute you omit is filled with the layout's demo value — "ACME Store, 123 Example Street"
on a real receipt means an attribute was dropped.

`AvonezPosPrinterClient::for($device)->jobs([...])` / `client.jobs({...})` list the server's jobs; `templates.strict` (or `strict: true` in JS) makes the server refuse missing required attributes.

`fromDevice()` clients record each print to `PrinterDevice::jobs()` (table
`avonez_pos_printer_jobs`); the print server itself offers no job list.

## Rules, References, and Templates

Read before executing:

- `config/avonez-laravel-pos-printer-client.php` — owner resolver, roles, tables, routes,
  Livewire aliases, timeouts
- publish tags: `-config`, `-views`, `-assets`, `-migrations`, or the umbrella
  `avonez-laravel-pos-printer-client`
- endpoints: `GET|POST /avonez-pos-printer/devices`,
  `GET /avonez-pos-printer/devices/{device}`,
  `POST /avonez-pos-printer/devices/{device}/sync`, guarded by `['web', 'auth']`
- layouts: `pos/kot`, `pos/bot`, `pos/estimate`, `pos/purchase`, `a4/estimate`,
  `a4/purchase`, `label/inventory-w-70-h-30-mm`
- exceptions: `PrinterUnreachable`, `PrinterRequestFailed` (carries `status`, `payload`,
  `job()`), `InvalidSetupCode`, `OwnerNotResolvable`, all extending `PosPrinterException`

## Examples

- a till pairs its counter printer by scanning the print server's QR code, then prints
  kitchen tickets through the `kot` role with no printer name in the POS code
- a head-office screen lists every branch's stations, read through the owner resolver, and
  reassigns the `label` role to new hardware without a deploy
- a nightly job on the counter machine prints an A4 purchase order server-side, catching
  `PrinterRequestFailed` and reading `job()` for the spooler's reason

## Anti-patterns

- do not document package internals here; keep the skill focused on adoption in Laravel apps
- do not assume the printer service is always available at localhost
- do not treat a failed fetch from an HTTPS page as a network fault before checking `isBlocked`
- do not print server-side from a hosted request; the print server is LAN-only
- do not expose `/avonez-pos-printer/devices` more widely than needed: the response carries
  print server tokens, so add `can:` middleware or the `routes.ability` config where being
  logged in is not enough
- do not hard-code printer names in POS code; assign a role and ask for the role
- do not trust a browser-supplied printer list for anything but printer names; the token
  comes only from the pairing payload
