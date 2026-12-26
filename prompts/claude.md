# `avonez-tech/avonez-laravel-pos-printer-client` — issues found integrating it, and how to fix them

Written for: an AI agent working in the package's own repository
(<https://github.com/AvonezTech/avonez-laravel-pos-printer-client>), with the
print-server API at hand.

Context for everything below. The package was integrated into a Laravel 13 /
Filament 5 point-of-sale application whose panel is served over **HTTPS**
(`https://ims.test`), against a print server running on the operator's own
machine at **`http://192.168.1.92:9123`** (plain HTTP, LAN address, version from
`/api/health`). PHP runs in a container, so the browser is the only side of the
application that can reach the print server at all.

Five issues, most important first. Each one states the symptom, the cause, what
the application had to build around it, and the change to make in the package.

> **Status, 2026-12-24: all five have been acted on**, and each carries a
> *Resolved* note below saying how. The symptom sections are kept as the record
> of what was observed during the integration — they describe the package at
> v1.0.0 and the print server as it was then, not either as it stands now. Where
> a symptom no longer holds, the *Resolved* note says so. Read the README, the
> bundled Boost skill and the print server's own `/docs` for current behaviour;
> treat this file as history plus a to-do list that is now empty.

---

## 1. A mixed-content block is reported as "nothing answered" (critical)

### Symptom

Pairing a print server from the bundled `scan-printer` component fails with:

```
Found the code, but nothing answered at http://192.168.1.92:9123.
Check that this terminal is on the same network as the print server.
```

The message is wrong in every particular. The terminal **is** on the same
network, and the server **is** answering — `curl http://192.168.1.92:9123/api/health`
from the same machine returns `{"status":"ok"}`. Hours were lost checking
firewalls, the server's bind address and the token before the real cause showed
up in the browser console.

### Cause

The page is `https://`. The print server is `http://` on a private IP. Browsers
block that fetch before it leaves the tab: it is **mixed content**, and a
private IP is not in the "potentially trustworthy" set. `fetch()` rejects with
a `TypeError`, which `PosPrinterClient.request()` turns into:

- `public/avonez-pos-printer.js:334-338` — every `fetch()` rejection becomes
  `new PosPrinterError('Could not reach the print server at …')` with no status,
- so `PosPrinterError.isUnreachable` (`status === 0`, line 36-38) is true,
- so `verify()` returns `{ ok: false, reason: 'unreachable' }` (line 156),
- so the component prints the "same network" copy (line 662-664).

A network failure and a browser policy block are indistinguishable at that
point, and the package guesses wrong. Only `localhost`, `127.0.0.1` and `[::1]`
are exempt from the rule, which is exactly why `http://localhost:9123` works
from the same page while `http://192.168.1.92:9123` cannot.

### What the application had to build around it

`App\Printing\Support\BrowserAddress` — a list of hosts the browser treats as
trustworthy, a `candidates()` method that derives loopback aliases from a
paired `base_url` and orders them loopback-first on a secure page, and an
`isBlockedOnSecurePage()` check used to word the interface's callouts. Every
print job carries a **list** of URLs and the page probes them with
`client.health()` until one answers. None of this is application-specific: it
belongs in the package.

### Change to make

1. Add the detection to the JS client. In `request()`, before mapping a
   `fetch()` rejection to a generic error, decide whether the browser can even
   make the request:

   ```js
   const TRUSTED_HOSTS = ['localhost', '127.0.0.1', '[::1]', '::1'];

   export function isMixedContentBlocked(url) {
     if (typeof window === 'undefined' || !window.isSecureContext) {
       return false;
     }

     try {
       const { protocol, hostname } = new URL(url);

       return protocol === 'http:' && !TRUSTED_HOSTS.includes(hostname);
     } catch {
       return false;
     }
   }
   ```

   Set a distinct flag on the error (`error.isBlocked = true`, and leave
   `isUnreachable` false), and give it its own message, naming the cause and the
   fix rather than the network:

   > This page is served over HTTPS, so the browser will not let it reach
   > `http://192.168.1.92:9123`. Use the print server's `localhost` address on
   > the machine it runs on (`http://localhost:9123`), or serve the print server
   > over HTTPS.

2. Carry the distinction through `verify()` (`reason: 'blocked'`) and
   `printers()`, and through the `scan-printer` and `printer-devices` Livewire
   views' copy.

3. Move `BrowserAddress`-style candidate derivation into the client, so callers
   do not each reinvent it:

   ```js
   export function addressesFor(baseUrl, { preferred = null, pageIsSecure = window.isSecureContext } = {})
   ```

   returning the preferred address first, then loopback aliases on the base
   URL's port, then the base URL itself — reordered to put reachable candidates
   first when the page is secure. Then add
   `PosPrinterClient.connectFirstReachable(urls, token)`, which probes
   `/api/health` across them and resolves to a client bound to whichever
   answered. That one method is what every integration actually wants.

### Resolved

All three. `isMixedContentBlocked()`, `addressesFor()` and
`PosPrinterClient.connectFirstReachable()` are exported from
`public/avonez-pos-printer.js`; a blocked address sets `PosPrinterError.isBlocked`
and leaves `isUnreachable` false, `verify()` reports `reason: 'blocked'`, and both
Livewire views word that case separately from a network fault.
`Support\BrowserAddress` is the PHP half.

---

## 2. A device has nowhere to record the address *this* browser can reach it on

### Symptom

Issue 1's workaround needs somewhere to keep "the counter PC reaches this
station at `http://localhost:9123`, even though it was paired as
`192.168.1.92`". `printer_devices` has `owner_type`, `owner_id`, `name`,
`base_url`, `token`, `is_active`, `last_seen_at`, a printers-synced timestamp
and `metadata`. There is no second address, and `base_url` must keep the value
the pairing code carried, because that is what other terminals on the LAN use.

### What the application had to build around it

The address is stuffed into `metadata['browser_url']`, read and written through
`App\Printing\Printing::preferredUrl()` / `setPreferredUrl()`. It works, but
an untyped bag is the wrong home for something the UI offers as a field, and
every integration will invent a different key for it.

### Change to make

Add a nullable `browser_url` column in a new migration, cast and documented on
`PrinterDevice`, defaulting to null (meaning "derive it"). Add
`PrinterDevice::browserUrls(bool $pageIsSecure = true): array` returning the
candidate list from issue 1 — `browser_url` first, then derived loopback
aliases, then `base_url` — so the server side and the JS agree on the order.
Accept it as an optional argument on `register()` and expose it in the bundled
`printer-devices` component.

### Resolved

`browser_url` is a nullable column of its own (migration
`2026_12_04_000000_add_browser_url_to_avonez_pos_printer_devices_table`), null
meaning "derive it". `PrinterDevice::browserUrls()` returns the candidate list in
the same order as the JS `addressesFor()`, and `register()` takes `browserUrl`.

---

## 3. Pairing by camera is impossible on exactly the setup the package targets

### Symptom

A counter PC on `https://` cannot pair a plain-HTTP LAN print server at all
through the bundled flow, and the two constraints pull in opposite directions:

- `getUserMedia()` (the QR scanner) requires a **secure** context, so the
  scanner only runs on `https://` or on `localhost`;
- a plain-HTTP LAN print server can only be fetched from an **insecure** page
  or from a `localhost` address.

So on `http://` the camera is unavailable; on `https://` the camera works and
the verification fetch is blocked. The only way through is to scan on `https://`
and then reach the server on `http://localhost:…`, which only works when the
print server runs on the same machine as the browser — and nothing in the
package says so.

### What the application had to build around it

The custom field at
`app/Printing/resources/views/forms/components/printer-setup-code.blade.php`
scans the code, derives loopback aliases, probes each with
`PosPrinterClient.verify()`, stores whichever answered, and words the two
failure cases differently. Pairing can also be completed by typing the address
and token, which builds the same `posprint://setup` payload so both routes end
in one code path.

### Change to make

1. Document the constraint prominently in the README, with the three supported
   topologies spelled out: print server on the same machine as the browser
   (use `localhost`); print server on the LAN with the panel served over plain
   HTTP; print server behind HTTPS with a certificate the terminal trusts.
2. Have the bundled scanner, after decoding, probe the derived candidate list
   rather than only `code.url`, and store the one that answered (issue 2).
3. When every candidate is blocked rather than silent, say so and offer the
   manual route instead of repeating the network advice.
4. Consider shipping the pairing code with an optional `local` parameter
   (`posprint://setup?url=…&local=http%3A%2F%2Flocalhost%3A9123&token=…`) so the
   print server itself can advertise the address its own host should use. That
   is a print-server change as well as a package one, and it would remove the
   guessing entirely.

### Resolved

All four, the pairing code's `local` parameter included: the print server now
advertises it and `SetupCode::$localUrl` reads it, so the address its own host
should use is no longer guessed. The bundled scanner probes the candidate list
and stores whichever answered, says when every candidate was blocked rather than
silent, and offers typing the address and token by hand. The README spells out
the supported topologies.

---

## 4. Print jobs cannot be listed, so a job history cannot be built

> **No longer true of either side.** Both changes below were made: the print
> server added `GET /api/jobs` and the package added a local job log. The
> symptom is kept as the record of what was true at the time.

### Symptom (as observed, print server and package v1.0.0 of December 2026)

The application was asked for a job list on each printer's page. It could not be
built, from the package or from the server:

- `GET http://192.168.1.92:9123/api/jobs` → **404** on the server as it ran
  then; only `GET /api/jobs/{id}` existed;
- the package exposed `job()` and nothing that listed;
- the README and CHANGELOG at v1.0.0 (the only release) mentioned no index.

A caller could therefore only ask about a job whose id it already kept, and the
package kept no record of the jobs it submitted.

### What the application had to build around it

The job list was dropped from scope.

### Change to make

Either is useful; the second is cheap and does not need the server to change.

1. **Server-side index.** Add `GET /api/jobs` to the print server
   (paginated, newest first, filterable by printer and status) and a
   `jobs(array $filters = []): Collection` method to the client, returning
   `PrintJob` objects. `JobStatus` already exists for the states.
2. **Local job log.** Record every submission the package makes in a
   `printer_jobs` table — device, printer, template, status, server job id,
   submitted-at, the operator — and expose `PrinterDevice::jobs()`. This also
   answers "what came out of this till today", which the server's own index
   could not, since the application is the only side that knows who pressed
   print.

Note for whoever does this: **the browser submits the jobs** in an integration
like this one, so a local job log needs a package endpoint the page can POST the
outcome to, not just a PHP-side hook.

### Resolved

Both, and they answer different questions — keep both.

- **The server's own list.** `GET /api/jobs` exists now: newest first, paginated
  (`page`, `per_page` up to 100), filterable by `printer`, `status` and an
  inclusive `since` timestamp, answering `{"data": […], "meta": {page, per_page,
  total}}`. The client exposes `jobs(array $filters = []): Collection` and
  `jobPage()`, which keeps the counts, plus `job(int $id)`. Viewing, reprinting
  or retrying a *saved document* stays app-only and is still not in the API.
- **The local log.** `PrinterJob` and the `avonez_pos_printer_jobs` table record
  every submission with its device, printer, template, role, status, remote job
  id and operator, through `PrinterDevice::jobs()`. The browser posts its
  outcomes to `POST /avonez-pos-printer/devices/{device}/jobs`, which is what a
  `fromDevice()` client does automatically — the note above was right that a
  PHP-side hook alone would have missed every browser-submitted job. This log
  also survives off-network, where the server's own index cannot be reached.

---

## 5. Undeclared attributes are rejected, and nothing helps a caller get them right

### Symptom

`POST /api/print` and `POST /api/templates/{template}/…` reject any attribute
the layout does not declare with a **422**, and silently substitute a saved
default — or the layout's own demo value — for anything omitted. There is no way
to learn what a layout declares except `GET /api/templates/{template}` and
reading the response.

This bit hard. The integration's first document builder sent a sensible-looking
payload (`paper`, `issuer`, `party`, `totals`, `footer`, `currency_symbol`,
`issued_on`) of which **not one key** was declared by any layout, so every print
would have 422'd. The mistake is easy to make and impossible to catch before a
live request.

### What the application had to build around it

Each layout's declared attributes were captured once through
`AvonezPosPrinterClient::templates()` and frozen into the test suite
(`tests/Feature/PrintingTest.php`, `TEMPLATE_ATTRIBUTES` and `ITEM_KEYS`), with
a test asserting that every document sends exactly the keys its layout
declares. That catches drift in CI, but it is the package's own contract being
re-specified in an application's tests.

### Change to make

1. Give `TemplateDefinition` the accessors a caller needs:
   `attributeNames(): array`, `requiredAttributeNames(): array`,
   `itemKeys(): array`, and `validate(array $attributes): array` returning the
   undeclared keys (empty when the payload is acceptable).
2. Have the template calls validate against the cached definition and throw a
   `PrinterRequestFailed` that names the offending keys **before** the request
   goes out, rather than surfacing a 422 from the far end.
3. Cache template definitions per device (they change only when the server is
   upgraded) and expose `AvonezPosPrinterClient::template(string $key)` as the
   documented way to discover them.
4. Document in the README that omitted attributes fall back to the layout's
   demo values. An operator who sees "ACME Store, 123 Example Street" on a real
   receipt needs to know that means an attribute was dropped, not that the
   application is misconfigured.

### Resolved

All four. `TemplateDefinition` carries `attributeNames()`,
`ownAttributeNames()`, `requiredAttributeNames()`, `itemKeys()` and
`validate()`; `templatePdf()`, `templateReceipt()` and `templatePrint()` check
the payload against the definition cached per server and throw before sending,
re-reading it once in case the server was upgraded; and
`AvonezPosPrinterClient::template($key)` is the documented way to discover a
layout. Tune it with the `templates` config section (`cache_ttl`, `validate`,
`strict`).

Two corrections to the symptom, from the server's current API:

- an omitted attribute falls back to the **default saved in the print server's
  Settings** first, and only then to the layout's demo value;
- **every** layout also accepts `business_name`, `business_phone`,
  `business_tax_id`, `tax_type`, `header` and `footer` on top of the attributes
  it declares, and those are *not* listed in its `attributes` map. Local
  validation allows them explicitly, or it would refuse a valid payload.

---

## Smaller notes

- **`SetupCode::looksLikeSetupCode()`** is the PHP name; the JS counterpart is
  `looksLikeSetupPayload()`. Naming them alike in both halves would save a
  wrong guess.
- **`PrinterConnection` from PHP is useless in a containerised dev setup.**
  Reaching the host's `127.0.0.1` from the container fails with
  `PrinterUnreachable`, and the LAN IP only works because that IP happens to be
  the host. Worth a README line: in any setup where PHP cannot route to the
  print server, the browser is the only client, and the PHP API is for pairing
  and bookkeeping only.
- **`fetchDevices()` returns tokens** to any page that asks. It is
  `credentials: 'same-origin'` and `cache: 'no-store'`, which is right, but the
  README should say plainly that the endpoint hands out bearer tokens for
  printers, so integrators gate it behind the right authorisation and keep it
  off pages that do not print.

### Resolved

All three. The JS exports `looksLikeSetupCode` as an alias of
`looksLikeSetupPayload`, so either name works; the README says that where PHP
cannot route to the print server the browser is the only client and the PHP API
is for pairing and bookkeeping; and it says plainly that the devices endpoint
carries print server tokens, pointing at `can:` middleware and the
`routes.ability` config.

---

## What has changed on the print server since this report

Written 2026-12-24, from the server's own `/docs` and OpenAPI document. The
package tracks all of it; this is here so nothing above is read as current.

- **`POST /api/preview` and `POST /api/templates/{template}/image` are gone.**
  The server no longer renders a job to screen images at all, so there is no
  preview endpoint and no `PreviewResult`. Render a PDF instead —
  `templatePdf()`, or `printTemplateInBrowser()` in the browser. Anything above
  that mentions previewing an upload means this withdrawn pair.
- **Printer types are `pos`, `laser` and `label`.** `thermal_bill_printer` and
  `inkjet_or_laser_printer` are still accepted on a request and still enum
  cases, but the server reports the new names; `PrinterType::canonical()` maps
  one onto the other.
- **A job's paper can be overridden per job**, through the `media` object on the
  template pdf, receipt and print endpoints — roll width, sheet size, label size
  and gap, or a label sheet format and how many labels of it are already used.
  `Data\Media` is the PHP side.
- **`GET /api/label-formats`** lists the label sheet grids configured in the app,
  which `a4/labels` needs as `media.label_format`.
- **A template reaches only the printer type holding its media**: `pos/*` a POS
  printer, `a4/*` a laser printer, `label/*` a label printer. Sending one
  elsewhere is a 422, which is why the bundled test print picks its layout by
  the printer's type.
- **The receipt (plain text) endpoint is POS-only.** A sheet or label layout has
  no text form and is refused.
- **Layout keys** are `pos/invoice`, `pos/estimate`, `pos/purchase`, `pos/kot`,
  `pos/bot`, `pos/manufacture-order`, `pos/transfer-slip`, `a4/invoice`,
  `a4/estimate`, `a4/purchase`, `a4/manufacture-order`, `a4/transfer-slip`,
  `a4/labels`, `label/product` and `label/inventory-w-70-h-30-mm`. Read
  `templates()` rather than hard-coding them. The customer receipt is
  `pos/invoice`; there is no `pos/receipt`, and the `receipt` role in the config
  is a different thing.

### The layouts update, 2026-12-26

- **A layout is stored data**, not part of the server's build: it is a definition
  document, and `/api/layouts` reads, writes, exports and imports them. So a
  definition can change between two calls to the same server, which is why
  `templates.cache_ttl` now defaults to 300 and `forgetTemplate()` exists.
  `Data\LayoutDefinition` is the PHP side.
- **Each layout carries `enabled` and `hidden`, outside its definition.**
  `enabled: false` withdraws it from `GET /api/templates` and makes every
  template endpoint refuse a job for it; `hidden` only keeps it out of the
  desktop app's own lists, and a hidden layout still prints.
  `PrinterRequestFailed::isTemplateDisabled()` tells that 422 from an unknown
  key.
- **The server reports `media: "receipt"` for POS layouts and `"label_sheet"`
  for `a4/labels`**, which the package's predicates had wrong: `isReceipt()` was
  false for every POS layout, and `a4/labels` matched none of the three. Both are
  fixed, with `"roll"` kept for an older server on the other end.
- **Quantities may arrive as six-decimal strings** and are formatted by the
  server for display; the package passes them through untouched. No layout
  requires `price` or `currency`.
---


For any changes and updates that requires changing the printer driver api itself, write in prompts/printer-driver.md

---
Go through the full prompt instruction and package.
For any ambiguous decissions and queries, ask first. After complete clarification, start updating the code.
Finally push to github and release new version from v1.x.y to v1.x.(y+1)