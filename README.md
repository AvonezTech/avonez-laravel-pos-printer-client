<div align="center">
    <h1>Avonez Laravel Pos Printer Client</h1>
</div>

<p align="center">
    <a href="https://packagist.org/packages/avonez-tech/avonez-laravel-pos-printer-client"><img src="https://img.shields.io/packagist/v/avonez-tech/avonez-laravel-pos-printer-client.svg?style=flat-square" alt="Packagist"></a>
    <a href="https://packagist.org/packages/avonez-tech/avonez-laravel-pos-printer-client"><img src="https://img.shields.io/packagist/php-v/avonez-tech/avonez-laravel-pos-printer-client.svg?style=flat-square" alt="PHP from Packagist"></a>
    <a href="https://packagist.org/packages/avonez-tech/avonez-laravel-pos-printer-client"><img src="https://badge.laravel.cloud/badge/avonez-tech/avonez-laravel-pos-printer-client?style=flat" alt="Laravel versions"></a>
    <a href="https://github.com/AvonezTech/avonez-laravel-pos-printer-client/actions"><img alt="GitHub Workflow Status (main)" src="https://img.shields.io/github/actions/workflow/status/AvonezTech/avonez-laravel-pos-printer-client/tests.yml?branch=main&label=Tests&style=flat-square"></a>
    <a href="https://packagist.org/packages/avonez-tech/avonez-laravel-pos-printer-client"><img src="https://img.shields.io/packagist/dt/avonez-tech/avonez-laravel-pos-printer-client.svg?style=flat-square" alt="Total Downloads"></a>
</p>

Connect a Laravel application to the Avonez POS print server: pair a print station by
scanning its QR code, remember which printer does which job, and print receipts, labels
and A4 documents from the till.

## How it fits together

The print server runs on the machine the printers are attached to and answers **only on
its own local network**. A hosted Laravel application cannot reach it, and that one fact
shapes the whole package:

```
┌──────────────┐   pairing code, printers      ┌────────────────────┐
│   Browser    │◀──────────────────────────────│   Print server     │
│ (POS till)   │──── print / render PDF ──────▶│  192.168.1.92:9123 │
└──────┬───────┘        (LAN only)             └────────────────────┘
       │
       │ store what it found · read back url + token
       ▼
┌──────────────────────────────────────────────┐
│  Laravel app (this package)                  │
│  devices · printers · roles, per owner       │
└──────────────────────────────────────────────┘
```

- **The browser prints.** A terminal's page talks to the print server directly, with the
  bundled JavaScript client. The server sends `Access-Control-Allow-Origin: *`, so this
  works from any origin.
- **Laravel remembers.** Print stations, their printers and the role assignments are
  stored server-side, scoped to an owner, and handed back to the browser on request.
- **Server-side printing still works** wherever the application does share the printers'
  network — an on-premise deployment, a local worker, `artisan` on the counter machine.

## Installation

The package requires PHP 8.4 or 8.5, Laravel 13, and Livewire 4.

```bash
composer require avonez-tech/avonez-laravel-pos-printer-client
```

Publish and run the migrations:

```bash
php artisan vendor:publish --tag="avonez-laravel-pos-printer-client-migrations"
php artisan migrate
```

Three tables are created: print stations, their printers, and the role assignments.

### Tell the package who owns a printer

Every print station belongs to an owner — a branch, an outlet, an organisation. The
package never guesses it, because only your application knows which one is current.
Register a resolver from a service provider:

```php
use AvonezPosPrinterClient\AvonezPosPrinterClient\Facades\AvonezPosPrinterClient;

public function boot(): void
{
    AvonezPosPrinterClient::resolveOwnerUsing(fn () => auth()->user()?->branch);
}
```

Or configure a class instead:

```php
use AvonezPosPrinterClient\AvonezPosPrinterClient\Contracts\ResolvesPrinterOwner;

class CurrentBranch implements ResolvesPrinterOwner
{
    public function resolvePrinterOwner(): ?Model
    {
        return auth()->user()?->branch;
    }
}
```

```dotenv
AVONEZ_POS_PRINTER_OWNER_RESOLVER="App\Printing\CurrentBranch"
```

Until one is configured, any owner-scoped call throws `OwnerNotResolvable` rather than
quietly returning another tenant's printers.

## Pairing a printer by QR code

The print server's pairing screen shows a QR code holding its address and token:

```
posprint://setup?url=http%3A%2F%2F192.168.1.92%3A9123&token=66JmhOEu...
```

Drop the component on a page and an operator can scan it:

```blade
<livewire:avonez-pos-printer.scan-printer />
```

The browser decodes the code, checks that the server answers, reads its printer list, and
only then asks Livewire to store it — because the browser is the side that can reach the
server at all. Re-scanning the same station updates its token instead of adding a
duplicate, which is how a till recovers after the server rotates one.

Scanning needs a camera, which browsers only allow on a **secure page**: HTTPS, or
`localhost`. Decoding uses the browser's own `BarcodeDetector` where available. Nothing is
bundled as a fallback, because these tills are often on an offline network where a CDN is
unreachable — so where `BarcodeDetector` is missing, either load a decoder yourself:

```blade
<script src="/js/jsQR.min.js"></script>  {{-- exposes window.jsQR --}}
```

or let the component fall back to pasting the code by hand, which it offers either way.

A code may also carry `local`, the address the print server's own machine should use for
itself — `posprint://setup?url=…&local=http%3A%2F%2Flocalhost%3A9123&token=…` — which the
package stores as the device's browser address. A malformed `local` is ignored.

### HTTPS pages and plain-HTTP print servers

Two browser rules pull in opposite directions:

- the camera (`getUserMedia`) needs a **secure** page — HTTPS or `localhost`;
- an HTTPS page may not fetch plain `http://` from a private IP. That is *mixed content*:
  the browser blocks it before the request leaves the tab. Only `localhost`, `127.0.0.1`
  and `[::1]` are exempt.

So a till on `https://` can scan a code for `http://192.168.1.92:9123` but cannot then
reach that address. Supported topologies:

| Print server | Panel served over | Works when |
| --- | --- | --- |
| On the **same machine** as the browser | HTTPS or HTTP | Use `http://localhost:<port>`. |
| On the LAN | Plain **HTTP** | The LAN address works directly, but the camera does not — type the address and token. |
| Behind **HTTPS** with a certificate the terminal trusts | HTTPS | Any address works. |

The package tells a blocked request from a silent network: `PosPrinterError.isBlocked` is
true (and `isUnreachable` false), `verify()` returns `reason: 'blocked'`, and the bundled
components explain the cause instead of blaming the network. After decoding, the scanner
probes a candidate list — the code's `local` address, then `http://localhost:<port>`, then
`http://127.0.0.1:<port>`, then the code's `url` — and stores the one that answered as the
device's `browser_url`, leaving `base_url` as paired so other terminals keep working.

```js
import { PosPrinterClient, addressesFor } from '/avonez-pos-printer/avonez-pos-printer.js';

const client = await PosPrinterClient.connectFirstReachable(
    addressesFor(device.url, { preferred: device.browser_url }),
    device.token,
);
```

`PrinterDevice::browserUrls()` returns the same ordered list on the PHP side.

You can also pair without the component:

```php
use AvonezPosPrinterClient\AvonezPosPrinterClient\Facades\AvonezPosPrinterClient;

$device = AvonezPosPrinterClient::register($scannedPayload, name: 'Front counter', browserUrl: 'http://localhost:9123');
```

## Choosing what prints where

Jobs ask for a **role**, not a printer, so no POS screen hard-codes hardware:

```blade
<livewire:avonez-pos-printer.printer-devices />
```

This screen lists the stations, lets an operator test a printer, and maps each role to a
printer. Roles come from config and default to `receipt`, `kot`, `bot`, `label` and
`document`.

```php
// A specific printer.
AvonezPosPrinterClient::assign('kot', $device, $printer, copies: 2);

// Or any printer of a type, letting the print server pick — so the role keeps
// working after the hardware behind it is swapped.
AvonezPosPrinterClient::assign('receipt', $device, type: PrinterType::POS);
AvonezPosPrinterClient::assign('label', $device, type: PrinterType::LABEL);

AvonezPosPrinterClient::assignment('kot')?->printer?->name;
```

The types are `PrinterType::POS`, `LASER` and `LABEL`. The print server's older spellings,
`thermal_bill_printer` and `inkjet_or_laser_printer`, are still cases and still accepted on
a request: `canonical()` maps one onto the name the server reports today, so a printer
paired before the rename keeps matching. Model scopes — `receipt()`, `label()`,
`document()`, `thermal()` — match every spelling of their type.

## Printing from the browser

```js
import { PosPrinterClient, fetchDevices } from '/avonez-pos-printer/avonez-pos-printer.js';

// Reads the stations this operator's owner has paired, with their tokens.
const { devices } = await fetchDevices();
const printer = PosPrinterClient.fromDevice(devices[0]);

// A predefined layout, on the printer that holds the "kot" role.
await printer.templatePrintForRole(devices[0].roles.kot, 'pos/kot', {
    heading: 'KITCHEN ORDER',
    table: 'T-04',
    items: [{ name: 'Paneer Tikka', quantity: 2, notes: 'Less spicy' }],
});

// A sheet of labels, carrying on past the ones already peeled off this sheet.
const [format] = await printer.labelFormats();

await printer.templatePrint('a4/labels', {
    items: [{ product_name: 'Cotton T-shirt', sku: 'E200L-BLU', price: 499, copies: 3 }],
}, { media: { label_format: format.id, skip: 7 } });

// A file the user picked.
const job = await printer.print(file, { printer: 'Receipt', copies: 2 });

if (job.status !== 'printed') {
    alert(job.error);
}
```

The script is served by the package, so it works with no build step and no publishing. To
serve it yourself instead:

```bash
php artisan vendor:publish --tag="avonez-laravel-pos-printer-client-assets"
```

### Browser API

| Call | Purpose |
| --- | --- |
| `health()` | Is the server up? Never throws; "no" is the answer. |
| `verify()` | Health plus a token check, as pairing needs. |
| `printers()` | The enabled printers. |
| `print(file, opts)` | Print a PDF or image. |
| `job(id)` / `jobs(filters)` | A recorded job, or a page of them with its counts. |
| `labelFormats()` | The label sheet formats configured on the server. |
| `PosPrinterClient.connectFirstReachable(urls, token)` | A client bound to the first address whose `/api/health` answers. |
| `addressesFor(baseUrl, opts)` / `isMixedContentBlocked(url)` | Candidate addresses, and whether the browser would block one. |
| `templates()` / `template(key)` | The layouts and the attributes each accepts. |
| `templatePrint(key, attributes, opts)` | Draw a layout and print it. |
| `templatePrintForRole(role, key, attributes)` | The same, on whichever printer holds a role. |
| `templatePdf(key, attributes, opts)` | A PDF `Blob`. |
| `templateReceipt(key, attributes, opts)` | The layout as plain text (POS layouts only). |
| `printTemplateInBrowser(key, attributes, opts)` | Open the browser's own print dialog. |

`templatePdf()`, `templateReceipt()`, `templatePrint()` and `templatePrintForRole()` each
take a `media` option, which overrides the paper for that one job.

`PosPrinterClient.fromDevice()` also records each `print()` and `templatePrint()` outcome
through the [job log](#job-history) (pass `logJobs: false` to opt out).

## Printing from the server

Only where the application shares the printers' network. Elsewhere this raises
`PrinterUnreachable`, whose message says so. In a setup where PHP cannot route to the print
server — a container, a hosted app — the browser is the only client, and the PHP API is for
pairing and bookkeeping only.

```php
use AvonezPosPrinterClient\AvonezPosPrinterClient\Facades\AvonezPosPrinterClient;

// On whichever printer holds the role.
$job = AvonezPosPrinterClient::printTemplateFor('kot', 'pos/kot', ['table' => 'T-04']);

// Or against one station.
$printer = AvonezPosPrinterClient::for($device);

$printer->health()->ok;
$printer->printers();                              // list<PrinterInfo>
$printer->templates();                             // list<TemplateDefinition>
$printer->labelFormats();                          // list<LabelFormat>
$printer->templatePdf('a4/estimate', [...]);       // raw PDF bytes
$printer->templateReceipt('pos/kot', [...])->text; // POS layouts only
$printer->print($uploadedFile, printer: 'Receipt', copies: 2);
$printer->jobPage(['status' => 'failed'])->total;  // jobs, with the server's counts
```

### Paper, per job

A job is drawn on the paper of the printer it reaches, or on the layout's own default where
no printer is named. `Media` overrides that for one job only — the case where a station
differs, or where a run of labels starts part way down a sheet:

```php
use AvonezPosPrinterClient\AvonezPosPrinterClient\Data\Media;

// A 58mm roll in a kitchen printer the rest of the shop loads with 80mm.
AvonezPosPrinterClient::printTemplateFor('kot', 'pos/kot', ['table' => 'T-04'], media: Media::roll(58));

// Labels on a laser printer, starting on the first free label of a part-used sheet.
$format = AvonezPosPrinterClient::labelFormats()[0];     // from GET /api/label-formats

$printer->templatePrint('a4/labels', $attributes, media: $format->toMedia(skip: 7));

Media::sheet('letter');                 // a page size for a laser document
Media::label(70, 30, gapMm: 2);         // one label's own size, on a label printer
$printer->printers()[0]->media();       // the paper that printer reports holding
```

A width or size the print server does not drive raises `PosPrinterException` before the
request leaves, rather than coming back as a 422.

A template reaches only the printer type that holds its media — `pos/*` a POS printer,
`a4/*` a laser printer, `label/*` a label printer — which `TemplateDefinition::reaches()`
will tell you before a job is sent.

### Layouts and their attributes

The print server rejects an attribute a layout never declared with a **422**, and
**silently fills any attribute you omit with the layout's own demo value**. A real receipt
reading "ACME Store, 123 Example Street" therefore means an attribute was dropped, not that
the application is misconfigured.

```php
$definition = AvonezPosPrinterClient::template('pos/receipt');   // cached per print server

$definition->attributeNames();          // everything accepted, business details included
$definition->ownAttributeNames();       // only this layout's own: ['heading', 'items', ...]
$definition->requiredAttributeNames();  // only what the server declares required
$definition->itemKeys();                // keys of one line item
$definition->validate($attributes);     // undeclared keys; [] when acceptable
$definition->printerType;               // the only type of printer it reaches
$definition->mediaKind;                 // 'roll', 'sheet' or 'label'
```

On top of its own attributes, **every layout also accepts `business_name`,
`business_phone`, `business_tax_id`, `tax_type`, `header` and `footer`**. Omit one and the
print server fills it from its own Settings; send one and yours wins.

`templatePrint()`, `templateReceipt()` and `templatePdf()` check the
payload against the cached definition and throw a `PrinterRequestFailed` naming the
offending keys *before* anything is sent. A cached definition is re-read once before it
refuses, in case the server was upgraded. Tune it in the `templates` config section
(`cache_ttl`, `validate`).

Responses come back as typed objects — `HealthStatus`, `PrinterInfo`, `PrintJob`,
`JobPage`, `ReceiptResult`, `TemplateDefinition`, `PageSize`, `LabelFormat`, `Media` — and failures as
exceptions that keep the print server's own wording, which is written for an operator:

| Exception | Means |
| --- | --- |
| `PrinterUnreachable` | Nothing answered. Usually the wrong network, which is normal. |
| `PrinterRequestFailed` | The server refused the job. Carries `status`, `payload` and `job()`. |
| `InvalidSetupCode` | A scanned payload was not a usable pairing code. |
| `OwnerNotResolvable` | No owner resolver is configured, or it returned nothing. |
| `PosPrinterException` | Base class for all of the above. |

## The devices endpoint

The browser needs each station's address **and token**, so the package exposes an
authenticated JSON endpoint that hands them over, marked `no-store`:

```
GET  /avonez-pos-printer/devices
GET  /avonez-pos-printer/devices/{device}
POST /avonez-pos-printer/devices            # pair from a scanned payload
POST /avonez-pos-printer/devices/{device}/sync
```

```
GET  /avonez-pos-printer/devices/{device}/jobs   # newest first, up to 100
POST /avonez-pos-printer/devices/{device}/jobs   # record the outcome of a print
```

**This endpoint hands out bearer tokens for printers.** Keep it behind the right
authorisation, and off pages that do not print. It is guarded by `['web', 'auth']` by default and scoped to the current owner. **Because
the response contains print server tokens, require more than being logged in** where that
matters — add a `can:` entry to the middleware, or name an ability:

```php
'routes' => [
    'middleware' => ['web', 'auth', 'can:manage-printers'],
    'ability' => 'manage-printers',
],
```

Tokens are encrypted at rest with your application key.

### Strict templates

By default the print server fills any attribute you omit with the layout's demo values. Set
`AVONEZ_POS_PRINTER_STRICT_TEMPLATES=true` (config `templates.strict`), or
`new PosPrinterClient({ ..., strict: true })` in the browser, to send `?strict=1` so the
server refuses a payload that leaves out a required attribute
(`TemplateDefinition::requiredAttributeNames()`). Requires a print server that supports it.

### Job history

Print servers that expose `GET /api/jobs` can be listed directly — newest first, filtered by
printer, status and `since`:

```php
AvonezPosPrinterClient::for($device)->jobs(['status' => 'failed', 'per_page' => 50]); // Collection<PrintJob>
```

```js
const { data, meta } = await client.jobs({ status: 'failed', perPage: 50 });
```

The server cannot know who pressed print, so the package also keeps its own record in `avonez_pos_printer_jobs`: device, printer, layout,
role, status, the server's job id, any error, the operator and the time.

```php
$device->jobs;                                   // newest first
$device->recordJob(['template' => 'pos/kot', 'status' => 'printed']);
```

The browser submits jobs in this kind of integration, so `fromDevice()` clients POST each
outcome to `devices/{device}/jobs`; server-side `printTemplateFor()` records its own. Run
`php artisan migrate` after upgrading — two migrations add `browser_url` to devices and the
jobs table.

## Configuration

```bash
php artisan vendor:publish --tag="avonez-laravel-pos-printer-client-config"
```

```dotenv
# A fallback server, for single-station setups and local development.
# Stations paired by QR code carry their own address and token instead.
AVONEZ_POS_PRINTER_BASE_URL=http://127.0.0.1:9123
AVONEZ_POS_PRINTER_TOKEN=

AVONEZ_POS_PRINTER_API_PREFIX=/api
AVONEZ_POS_PRINTER_HEALTH_ENDPOINT=/api/health

AVONEZ_POS_PRINTER_TIMEOUT=10
AVONEZ_POS_PRINTER_CONNECT_TIMEOUT=3
AVONEZ_POS_PRINTER_RETRIES=0

AVONEZ_POS_PRINTER_OWNER_RESOLVER=
```

Also configurable: `roles`, `tables`, `routes`, `livewire.components` and the scanner's
camera settings. Restyle the screens by publishing the views:

```bash
php artisan vendor:publish --tag="avonez-laravel-pos-printer-client-views"
```

## Layouts

The print server draws these, each accepting its own attributes — ask it with
`templates()` rather than hard-coding them:

| Key | Paper |
| --- | --- |
| `pos/kot`, `pos/bot` | 80mm roll — kitchen and bar tickets |
| `pos/estimate`, `pos/purchase` | 80mm roll — receipts |
| `a4/estimate`, `a4/purchase` | A4 sheet |
| `label/inventory-w-70-h-30-mm` | 70 × 30mm label |

## Changelog

Please see [CHANGELOG](CHANGELOG.md) for more information on what has changed recently.

## Contributing

Thank you for considering contributing to Avonez Laravel Pos Printer Client! Please review our [contributing guide](.github/CONTRIBUTING.md) to get started.

## Security Vulnerabilities

Please review [our security policy](.github/SECURITY.md) on how to report security vulnerabilities.

## Credits

- [AvonezTech](https://github.com/AvonezTech)
- [All Contributors](../../contributors)

## License

Avonez Laravel Pos Printer Client is open-sourced software licensed under the [MIT license](LICENSE.md).
