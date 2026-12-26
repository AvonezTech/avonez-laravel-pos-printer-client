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
use AvonezPosPrinterClient\AvonezPosPrinterClient\Enums\PrinterType;

AvonezPosPrinterClient::assign('kot', $device, $printer, copies: 2);
AvonezPosPrinterClient::assign('receipt', $device, type: PrinterType::POS);
AvonezPosPrinterClient::assign('label', $device, type: PrinterType::LABEL);
```

Types are `PrinterType::POS`, `LASER` and `LABEL`. The server's older spellings
(`thermal_bill_printer`, `inkjet_or_laser_printer`) still work; `canonical()` maps one onto
the current name, so a printer paired before the rename keeps matching a role.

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

Other calls: `health()`, `verify()`, `printers()`, `print(file, opts)`, `job(id)`,
`jobs(filters)`, `labelFormats()`, `templates()`, `template(key)`, `templatePrint()`,
`templatePdf()` (Blob), `templateReceipt()` (plain text, POS layouts only),
`printTemplateInBrowser()`.

There is no preview endpoint: the server renders PDFs, not screen images. Show an operator
a `templatePdf()` Blob in an `<iframe>`, or call `printTemplateInBrowser()`.

### 6. Print from the server only where the network allows

```php
$job = AvonezPosPrinterClient::printTemplateFor('kot', 'pos/kot', ['table' => 'T-04']);

$printer = AvonezPosPrinterClient::for($device);
$printer->health()->ok;
$printer->templatePdf('a4/estimate', ['document_number' => 'EST-1']);
```

A job is drawn on the paper of the printer it reaches. `Data\Media` overrides that for one
job — a 58mm roll in a printer the rest of the shop loads with 80mm, or a run of labels
starting past the ones already peeled off a sheet:

```php
use AvonezPosPrinterClient\AvonezPosPrinterClient\Data\Media;

AvonezPosPrinterClient::printTemplateFor('kot', 'pos/kot', $attributes, media: Media::roll(58));

$format = AvonezPosPrinterClient::labelFormats()[0];      // GET /api/label-formats
$printer->templatePrint('a4/labels', $attributes, media: $format->toMedia(skip: 7));
```

`a4/labels` needs a `label_format`, since a sheet of labels is a grid the server has to be
told about; the formats are configured in the print server app. A width the server does not
drive raises `PosPrinterException` before the request leaves. A template reaches only the
printer type holding its media (`pos/*` POS, `a4/*` laser, `label/*` label), which
`TemplateDefinition::reaches($printer)` answers without a round trip.

Ask for a layout's accepted attributes with `AvonezPosPrinterClient::template($key)`
(cached per server for `templates.cache_ttl`, 300s) instead of guessing: the server rejects an
undeclared attribute with a 422, so the package checks `$definition->validate($attributes)`
and throws before sending. An attribute you omit falls back to the default saved in the
server's Settings, or to the layout's demo value — "ACME Store, 123 Example Street" on a real
receipt means an attribute was dropped.

A layout is stored data the operator can correct on a running server, so that cache can lag.
Call `AvonezPosPrinterClient::forgetTemplate($key)` (or `forgetTemplate()` for all of a
station's) when the app knows a layout changed; `templates()` itself is never cached.

Send quantities as you hold them, numbers or strings: the server formats `"1000.000000"` for
display, so do not round first. No layout requires `price` or `currency`.

Every layout also accepts `business_name`, `business_phone`, `business_tax_id`, `tax_type`,
`header` and `footer` on top of its own attributes. Use `ownAttributeNames()` for the fields
a form should show and `attributeNames()` for everything accepted.

An operator can turn a layout off under Layouts on the till. `templates()` stops listing it
and every template endpoint refuses a job for it with a 422 in the server's own words, so a
shorter template list is expected rather than a fault. Tell that apart from a misspelled key
with `PrinterRequestFailed::isTemplateDisabled()` — the first is someone's decision, the
second a bug in the app. Do not pre-flight it; the 422 is enough.

### 7. Manage layouts, where the app should (optional)

Printing needs none of this. `AvonezPosPrinterClient::layouts($device)` and `layout($key)`
read every stored layout as `Data\LayoutDefinition` (`origin`, `enabled`, `hidden`,
`definition`), turned-off ones included; the writes are on the connection —
`saveLayout()`, `setLayoutState()`, `deleteLayout()`, `exportLayouts()`,
`inspectLayoutBundle()`, `importLayouts()`, `resetLayouts()`. A replacement may not drop an
attribute its callers send or change its media; the server refuses that with a 422 naming
what to put back, so do not re-check the rule in PHP. Bundles are decoded arrays holding a
list, written as `*.print-layout.json`.

`AvonezPosPrinterClient::for($device)->jobPage([...])` / `client.jobs({...})` list the
server's own jobs with its counts; `templates.strict` (or `strict: true` in JS) makes the
server refuse missing required attributes. Viewing, reprinting and retrying a saved document
is app-only and not in the API.

`fromDevice()` clients also record each print to `PrinterDevice::jobs()` (table
`avonez_pos_printer_jobs`), which survives off-network where the server's own list does not.

## Rules, References, and Templates

Read before executing:

- `config/avonez-laravel-pos-printer-client.php` — owner resolver, roles, tables, routes,
  Livewire aliases, timeouts
- publish tags: `-config`, `-views`, `-assets`, `-migrations`, or the umbrella
  `avonez-laravel-pos-printer-client`
- endpoints: `GET|POST /avonez-pos-printer/devices`,
  `GET /avonez-pos-printer/devices/{device}`,
  `POST /avonez-pos-printer/devices/{device}/sync`, guarded by `['web', 'auth']`
- layouts: `pos/invoice` (the customer receipt — there is no `pos/receipt`), `pos/estimate`,
  `pos/purchase`, `pos/kot`, `pos/bot`, `pos/manufacture-order`, `pos/transfer-slip`,
  `a4/invoice`, `a4/estimate`, `a4/purchase`, `a4/manufacture-order`, `a4/transfer-slip`,
  `a4/labels`, `label/product`, `label/inventory-w-70-h-30-mm` — read `templates()` rather
  than hard-coding this list: layouts are stored data on the server and can be added there
- exceptions: `PrinterUnreachable`, `PrinterRequestFailed` (carries `status`, `payload`,
  `job()`, `isTemplateDisabled()`), `InvalidSetupCode`, `OwnerNotResolvable`, all extending
  `PosPrinterException`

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
- do not confuse the `receipt` **role** in the config with a layout key: the customer
  receipt is `pos/invoice`, and `pos/receipt` does not exist
- do not treat `isReceipt()`, `isLabel()` and `isDocument()` as mutually exclusive:
  `a4/labels` is a sheet, in a laser printer, carrying labels, and answers two of them
- do not send a layout to the wrong printer type, or a `label/*` job without the label
  size and an `a4/labels` job without a `label_format`
- do not set a `media` field to null to mean "default": omit it, or the server is told to
  override the printer with nothing
- do not trust a browser-supplied printer list for anything but printer names; the token
  comes only from the pairing payload
