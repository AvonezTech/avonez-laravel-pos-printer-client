<div align="center">
    <h1>Avonez Laravel Pos Printer Client</h1>
</div>

<p align="center">
    <a href="https://packagist.org/packages/avonez-tech/avonez-laravel-pos-printer-client"><img src="https://img.shields.io/packagist/v/avonez-tech/avonez-laravel-pos-printer-client.svg?style=flat-square" alt="Packagist"></a>
    <a href="https://packagist.org/packages/avonez-tech/avonez-laravel-pos-printer-client"><img src="https://img.shields.io/packagist/php-v/avonez-tech/avonez-laravel-pos-printer-client.svg?style=flat-square" alt="PHP from Packagist"></a>
    <a href="https://packagist.org/packages/avonez-tech/avonez-laravel-pos-printer-client"><img src="https://badge.laravel.cloud/badge/avonez-tech/avonez-laravel-pos-printer-client?style=flat" alt="Laravel versions"></a>
    <a href="https://github.com/avonez-tech/avonez-laravel-pos-printer-client/actions"><img alt="GitHub Workflow Status (main)" src="https://img.shields.io/github/actions/workflow/status/avonez-tech/avonez-laravel-pos-printer-client/tests.yml?branch=main&label=Tests&style=flat-square"></a>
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
│ (POS till)   │──── print / preview ─────────▶│  192.168.1.92:9123 │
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

You can also pair without the component:

```php
use AvonezPosPrinterClient\AvonezPosPrinterClient\Facades\AvonezPosPrinterClient;

$device = AvonezPosPrinterClient::register($scannedPayload, name: 'Front counter');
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
AvonezPosPrinterClient::assign('receipt', $device, type: PrinterType::THERMAL_BILL_PRINTER);

AvonezPosPrinterClient::assignment('kot')?->printer?->name;
```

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

// Show the operator what will come out, before anything is sent.
const { pages } = await printer.templateImage('pos/kot', { table: 'T-04' });
document.querySelector('img').src = pages[0];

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
| `print(file, opts)` / `preview(file, opts)` | Print or render a PDF or image. |
| `job(id)` | A recorded job and its outcome. |
| `templates()` / `template(key)` | The layouts and the attributes each accepts. |
| `templatePrint(key, attributes, opts)` | Draw a layout and print it. |
| `templatePrintForRole(role, key, attributes)` | The same, on whichever printer holds a role. |
| `templateImage(key, attributes, opts)` | PNG data URIs, for an on-screen preview. |
| `templatePdf(key, attributes)` | A PDF `Blob`. |
| `templateReceipt(key, attributes, opts)` | The layout as plain text. |
| `printTemplateInBrowser(key, attributes)` | Open the browser's own print dialog. |

## Printing from the server

Only where the application shares the printers' network. Elsewhere this raises
`PrinterUnreachable`, whose message says so.

```php
use AvonezPosPrinterClient\AvonezPosPrinterClient\Facades\AvonezPosPrinterClient;

// On whichever printer holds the role.
$job = AvonezPosPrinterClient::printTemplateFor('kot', 'pos/kot', ['table' => 'T-04']);

// Or against one station.
$printer = AvonezPosPrinterClient::for($device);

$printer->health()->ok;
$printer->printers();                              // list<PrinterInfo>
$printer->templates();                             // list<TemplateDefinition>
$printer->templatePdf('a4/estimate', [...]);       // raw PDF bytes
$printer->templateReceipt('pos/kot', [...])->text;
$printer->print($uploadedFile, printer: 'Receipt', copies: 2);
```

Responses come back as typed objects — `HealthStatus`, `PrinterInfo`, `PrintJob`,
`PreviewResult`, `ReceiptResult`, `TemplateDefinition`, `PageSize` — and failures as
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

It is guarded by `['web', 'auth']` by default and scoped to the current owner. **Because
the response contains print server tokens, require more than being logged in** where that
matters — add a `can:` entry to the middleware, or name an ability:

```php
'routes' => [
    'middleware' => ['web', 'auth', 'can:manage-printers'],
    'ability' => 'manage-printers',
],
```

Tokens are encrypted at rest with your application key.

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

- [AvonezTech](https://github.com/avonez-tech)
- [All Contributors](../../contributors)

## License

Avonez Laravel Pos Printer Client is open-sourced software licensed under the [MIT license](LICENSE.md).
