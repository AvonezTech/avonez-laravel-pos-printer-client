# Release Notes

## [Unreleased](https://github.com/AvonezTech/avonez-laravel-pos-printer-client/compare/v1.0.5...HEAD)

### Added

- `PrinterRequestFailed::isTemplateDisabled()`, true when a job was refused because an
  operator turned that layout off on the print server rather than because the key or the
  payload is wrong. Both come back as a 422 carrying the server's own wording, but a wrong
  key is a bug in the application and a turned-off layout is a decision someone can
  reverse. False against a print server that predates the switch.
- `PrinterConnection::forgetTemplate(?string $key = null)` and
  `AvonezPosPrinterClient::forgetTemplate()`, dropping one cached layout definition for a
  print server or all of them, for an application that knows a layout changed and does not
  want to wait out `templates.cache_ttl`. `templates()` is uncached, so it needs no
  dropping.
- `Data\LayoutDefinition` and the layout management calls on `PrinterConnection`, from the
  print server's new `/api/layouts` endpoints: `layouts()`, `layout()`, `saveLayout()`,
  `deleteLayout()`, `setLayoutState()`, `exportLayouts()`, `inspectLayoutBundle()`,
  `importLayouts()` and `resetLayouts()`, with `AvonezPosPrinterClient::layouts()` and
  `layout()` for the reads. A layout is stored data on the print server now, so a host
  application can add one, correct one, turn one off or carry a set between installations
  instead of sending an operator to the desktop app on the till. Printing needs none of
  it. The server owns the rule that a layout in use keeps the attributes its callers send;
  a breach comes back as a 422 naming what to put back, unchanged.

### Changed

- `templates.cache_ttl` now defaults to **300** seconds, down from 3600. A layout is stored
  data an operator can correct on a running server, not something that changes only on
  upgrade, and the call is cheap and local. No signature changed; set
  `AVONEZ_POS_PRINTER_TEMPLATE_CACHE_TTL` to keep the old value.
- The `templates` config comment no longer promises that layout definitions change only
  when the print server is upgraded, which is no longer true.
- The README's layout table lists all fifteen keys the print server draws, the five new
  ones included, and the example reads `pos/invoice` — the customer receipt — rather than
  `pos/receipt`, which has never been a layout. The `receipt` role in the config is a
  different thing and the two read as one before.

### Fixed

- `TemplateDefinition::isReceipt()` was false for every POS layout. The print server
  reports `media: "receipt"` and the method only accepted `"roll"`, so `pos/kot`,
  `pos/bot`, `pos/invoice`, `pos/estimate`, `pos/purchase` and both new `pos/*` documents
  all reported false. Both spellings are accepted now, `"roll"` kept for an older print
  server on the other end.
- `a4/labels` matched none of `isLabel()`, `isDocument()` or `needsLabelFormat()`: it
  reports `media: "label_sheet"`, which none of the three allowed for, so the one layout
  that genuinely needs `media.label_format` was the one reporting it did not. It now
  satisfies all three — a sheet, in a laser printer, carrying labels. The three predicates
  were never mutually exclusive.

## [v1.0.5](https://github.com/AvonezTech/avonez-laravel-pos-printer-client/compare/v1.0.4...v1.0.5) - 2026-12-26

Tracks the print server's layouts update. A layout is stored data there now — a definition document an operator can add, correct or withdraw on a running server, rather than something compiled into its build.

Nothing in the print server's existing API changed shape, so this release is additive: no method signature, return type, constructor parameter or config key is altered, and a `templates.cache_ttl` of 300 seconds replaces 3600 because a definition can now change between two calls.

It also fixes two predicates that were wrong against the *current* print server, not only the new one: `isReceipt()` answered false for every POS layout, and `a4/labels` matched none of `isLabel()`, `isDocument()` or `needsLabelFormat()`.

## [v1.0.4](https://github.com/AvonezTech/avonez-laravel-pos-printer-client/compare/v1.0.3...v1.0.4) - 2026-12-24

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

## \[Stable Release\](https://github.com/AvonezTech/avonez-laravel-pos-printer-client/compare/v1.0.0...Stable Release) - 2026-12-08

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
