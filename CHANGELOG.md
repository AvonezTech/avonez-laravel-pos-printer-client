# Release Notes

## [Unreleased](https://github.com/AvonezTech/avonez-laravel-pos-printer-client/compare/Stable Release...HEAD)

Tracks the print server's updated API.

### Added

- `labelFormats()` and `labelFormat($id)` on `PrinterConnection`, and
  `AvonezPosPrinterClient::labelFormats()`, reading the print server's configured label
  sheet formats from `GET /api/label-formats`, as `LabelFormat` objects.
- `Data\Media`, the per-job paper override now accepted by the template pdf, receipt and
  print endpoints: `Media::roll()`, `sheet()`, `label()` and `labelSheet()`, with a
  `media:` argument on `templatePdf()`, `templateReceipt()`, `templatePrint()` and
  `printTemplateFor()`, and a `media` option on the matching JavaScript calls. A value the
  print server does not drive raises `PosPrinterException` before the request is sent.
- `PrinterType::POS`, `LASER` and `LABEL`, the spellings the print server reports now, with
  `canonical()` mapping the two older ones onto them, plus `isReceipt()`, `isLabel()`,
  `isDocument()`, `media()`, `current()` and `valuesFor()`.
- The label size and page size a printer reports, alongside the roll width: new
  `label_width_mm`, `label_height_mm` and `page_size` columns on the printers table (one
  new migration), carried through pairing, sync, `PrinterInfo` and the browser payload.
- `Printer` scopes `receipt()`, `label()` and `document()`, and matching `is*()` methods;
  `thermal()` and `isThermal()` now cover label hardware and every spelling of a type.
- `TemplateDefinition::$document`, `$printerType` and `$mediaKind` from the templates
  endpoint, with `isLabel()`, `isDocument()`, `needsLabelFormat()`, `reaches()` and
  `ownAttributeNames()`.
- `jobPage()` on `PrinterConnection`, returning the job list with the counts the server
  reports as a `JobPage`.

### Changed

- Every template now also accepts `business_name`, `business_phone`, `business_tax_id`,
  `tax_type`, `header` and `footer`, which the print server fills from its Settings when
  omitted. `attributeNames()` and `accepts()` include them, so a payload carrying one is no
  longer refused locally; `ownAttributeNames()` returns only the layout's own.
- `Printer::scopeThermal()` matches POS and label printers under either spelling, where it
  previously matched only the literal `thermal_bill_printer`.
- The paired printer list is validated from one place, `PrinterInfo::rules()`, used by both
  device endpoints and both Livewire components.
- The printer type picker offers only the spellings the print server reports today.
- The printer-devices screen's test print now picks a layout the chosen printer can take —
  `pos/kot`, `a4/invoice` or `label/product` — instead of always sending `pos/kot`, which a
  label or laser printer refuses. The screen also shows a printer's label or page size, not
  only a roll width.

### Removed

- `preview()` and `templateImage()`, and the `PreviewResult` object, in PHP and in the
  browser client: the print server has withdrawn `POST /api/preview` and
  `POST /api/templates/{template}/image`. Render a PDF instead — `templatePdf()`, or
  `printTemplateInBrowser()` in the browser.

## [Stable Release](https://github.com/AvonezTech/avonez-laravel-pos-printer-client/compare/v1.0.0...Stable Release) - 2026-12-08

### Changed

- Raised the support floor to PHP 8.4, Laravel 13 and Livewire 4. Applications on
  PHP 8.3, Laravel 12 or Livewire 3 should stay on v1.0.2.

## [v1.0.0](https://github.com/AvonezTech/avonez-laravel-pos-printer-client/compare/...v1.0.0) - 2026-12-03

Initial stable release.

### Added

- `AvonezPosPrinterClient` facade and `PrinterConnection` for talking to an Avonez POS print server.
- `PrinterDevice`, `Printer` and `PrinterAssignment` models with the three package migrations.
- Per-owner printer resolution through the `ResolvesPrinterOwner` contract.
- Livewire components `ScanPrinter` for pairing a print station by setup code and `PrinterDevices` for managing paired devices, registered under configurable aliases.
- Device and printer endpoints behind the configured middleware, plus a public `avonez-pos-printer.js` browser client route.
- Typed data objects (`PrinterInfo`, `PrintJob`, `ReceiptResult`, `PreviewResult`, `TemplateDefinition`, `PageSize`, `HealthStatus`) and enums (`PrinterType`, `PrinterConnection`, `JobStatus`).
- Dedicated exceptions: `PrinterUnreachable`, `PrinterRequestFailed`, `InvalidSetupCode`, `OwnerNotResolvable`.
- Publish tags for config, views, assets and migrations, and a bundled Laravel Boost skill.
- Support for PHP 8.3–8.5, Laravel 12 and 13, and Livewire 3 and 4.
