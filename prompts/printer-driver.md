# Print server (printer driver) changes requested by the Laravel client

> Status, 2026-12-26: items 1–3 are **delivered** and the package consumes them.
> Item 5 is **settled** by the layouts update: a layout now declares its media as
> stored data, and `a4/labels` reports `label_sheet`. Items 4 and 6 are still
> open. Each item keeps its original request for the record, with a note saying
> what actually shipped.

Changes below need the print server API itself, not this package. The client
works without them (see "Client behaviour today"); each one removes a workaround.

## 1. `GET /api/jobs` — list jobs

**Requested:** only `GET /api/jobs/{id}` existed (`GET /api/jobs` answered 404), so a
caller could only ask about a job whose id it already kept.

- Newest first, paginated (`?page=`, `?per_page=`, default 25, max 100).
- Filters: `printer` (id), `status` (`pending|printed|failed`), `since` (ISO 8601).
- Shape: `{"data": [<job as in GET /api/jobs/{id}>], "meta": {"page", "per_page", "total"}}`.
- Same bearer-token auth and error shape (`{"message": "..."}`) as the other endpoints.

### Delivered

As asked, to the letter, including the `meta` counts and the inclusive `since`
filter. The client reads it through `PrinterConnection::jobs(array $filters = [])`
and `jobPage()`, which keeps the counts, and the JS `jobs(filters)`.

The package still keeps its own log in `avonez_pos_printer_jobs`, and should: it
records the operator, which the server cannot know, and it survives off-network,
where the server's own index cannot be reached. The two answer different
questions.

## 2. `local` parameter in the pairing code

**Requested:** an optional `local` parameter on the QR code / pairing URI, holding the
address the print server's *own host* should use for itself:

```
posprint://setup?url=http%3A%2F%2F192.168.1.92%3A9123&local=http%3A%2F%2Flocalhost%3A9123&token=...
```

- `url` stays the LAN address other terminals use; `local` is `http://localhost:<port>`
  on the same port the server listens on.
- Codes without it keep working, and the client derives loopback aliases itself.
- This removes the guessing on HTTPS pages, where a plain-HTTP LAN address is blocked as
  mixed content and only loopback addresses are reachable.

### Delivered

The client parses and stores it as `SetupCode::$localUrl` and the device's
`browser_url`, and prefers it when probing addresses.

## 3. Template definitions: say which attributes are required

**Requested:** `GET /api/templates/{template}` returned only `attributes` (the defaults),
which doubled as the list of accepted keys. Also wanted:

- `required`: attribute names the layout cannot print without. Omitted attributes fell
  back silently to the layout's demo values ("ACME Store, 123 Example Street"), so a
  dropped field produced a plausible but wrong receipt.
- `item_keys`: keys accepted on one entry of a line-item list (for example `items`), so
  callers need not infer them from the demo row.
- Optionally a strict mode (for example `?strict=1` on the print endpoints) rejecting a
  request that leaves a required attribute out, instead of substituting demo values.

### Delivered

All three, plus more than was asked for: the definition now also reports
`document`, `printer_type` and `media`, which is what lets a caller tell before
sending that a layout cannot reach a chosen printer. Omitted attributes now fall
back to the **default saved in the server's Settings** first, and only then to a
demo value, which is a real improvement on the original complaint.

The client reads all of it (`requiredAttributeNames()`, `itemKeys()`,
`$printerType`, `$mediaKind`, `reaches()`), and `?strict=1` is wired to the
`templates.strict` config key.

## 4. HTTPS and CORS

**Open.** Not verified against the current build; the documented base URL is still
plain HTTP.

Browsers on an HTTPS page can only reach the server over HTTPS or loopback. If the server
can optionally serve TLS (a configurable certificate, or a documented reverse-proxy
setup), the "print server behind HTTPS" topology in the README becomes practical for LAN
terminals. CORS must allow the `Authorization` header and `POST`/`OPTIONS` from the
application's origin, as it does today.

## 5. Say in the template definition when a layout needs a label format

**Settled, 2026-12-26.** The server reports `media: "label_sheet"` for `a4/labels`, read
from its stored definition — a machine-readable answer, which is what was asked for, in a
third form. `needsLabelFormat()` now reads that first and keeps the two older guesses
behind it; `isLabel()` and `isDocument()` both answer true for a sheet of labels, which is
what it is. The original request is kept below for the record.

**Was:** `a4/labels` cannot print without `media.label_format`, but nothing in
`GET /api/templates/{template}` says so: `label_format` is a *media* field, while
`required` lists *attributes*, so the two never meet. A caller learns about it
from the prose in `/docs` or from a 422.

Please declare it in the definition — either by listing `label_format` in
`required`, or with a flag such as `"requires": ["media.label_format"]`. Any
machine-readable form will do.

The client currently infers it from `document == "label"` together with
`media == "sheet"` (`TemplateDefinition::needsLabelFormat()`), which is a guess
about a rule the server knows for certain: it is modelled on the shape
`label/product` returns, and `a4/labels`' own `document` value has not been read
from a live server, since doing so needs a token. Confirming or declaring it
would settle the matter either way.

## 6. Answer 404 for an unknown path, before checking the token

**New.** Every path under `/api` answers **401** without a valid token, including
paths that do not exist — the token is checked before routing. That is safe, but
it makes the API impossible to probe: when the December 2026 update withdrew
`POST /api/preview` and `POST /api/templates/{template}/image`, there was no way
to confirm from outside that they were gone rather than merely undocumented, and
the client had to be updated from `/docs` alone.

Routing before authenticating, so an unknown path answers 404 and a known one
401, would cost nothing: a 404 on a path that was never valid leaks nothing a
published `/docs` does not already give away.

## Client behaviour today

- Mixed-content blocks are detected in the browser and reported as `isBlocked`.
- Undeclared attributes are refused client-side against the cached template definition,
  with the six shared business attributes (`business_name`, `business_phone`,
  `business_tax_id`, `tax_type`, `header`, `footer`) allowed explicitly, since the
  server accepts them on every layout without listing them in `attributes`.
- A media value the server does not drive — an odd roll width, an unknown sheet size, a
  gap or skip out of range — is refused before the request leaves.
- Jobs are logged locally as well as read from the server's index; the local log is what
  records the operator and what works off-network.
- Layouts are read and written as stored data through `/api/layouts` (`LayoutDefinition`,
  `layouts()`, `saveLayout()`, `setLayoutState()`, the import and export calls). The rule
  that a layout in use keeps the attributes its callers send is left to the server, which
  refuses a breach with a 422 naming what to put back.
- A layout an operator turned off is read from the server's own 422 wording, through
  `PrinterRequestFailed::isTemplateDisabled()`, rather than pre-flighted.
