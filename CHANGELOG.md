# Release Notes

## [Unreleased](https://github.com/AvonezTech/avonez-laravel-pos-printer-client/compare/Stable Release...HEAD)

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
